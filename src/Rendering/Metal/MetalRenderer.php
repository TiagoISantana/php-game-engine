<?php

declare(strict_types=1);

namespace GameEngine\Rendering\Metal;

use FFI;
use FFI\CData;
use GameEngine\Rendering\Frustum;
use GameEngine\Rendering\LocalLightOcclusion;
use GameEngine\Rendering\ParticlePass;
use GameEngine\Rendering\PostProcessing;
use GameEngine\Rendering\RayShadowBvh;
use GameEngine\Rendering\RayShadowScene;
use GameEngine\Rendering\Renderer;
use GameEngine\Rendering\SceneRenderer;
use GameEngine\Rendering\SdfProbeCache;
use GameEngine\Rendering\SignedDistanceField;
use GameEngine\Rendering\SunShadowProjection;
use GameEngine\Rendering\TextureImage;
use GameEngine\Rendering\ViewportBounds;
use GameEngine\Rendering\ViewportKind;
use GameEngine\Rendering\ViewportProjection;
use GameEngine\Scene\CameraEffect;
use GameEngine\Scene\GlobalLighting;
use GameEngine\Scene\GPUParticles3D;
use GameEngine\Scene\Light3D;
use GameEngine\Scene\LightKind;
use GameEngine\Scene\Material3D;
use GameEngine\Scene\Mesh;
use GameEngine\Scene\MeshInstance3D;
use GameEngine\Scene\Scene;
use GameEngine\Scene\Skin3D;
use GameEngine\Scene\SkinnedMesh3D;
use GL\Buffer\FloatBuffer;
use GL\Math\Mat4;
use GL\Math\Vec3;
use RuntimeException;
use SplObjectStorage;

/** @internal Draws the 3D scene with Metal and shares it with the existing overlays and screen effects. */
final class MetalRenderer implements SceneRenderer
{
    private const PRESENT_VERTEX = <<<'GLSL'
        #version 410 core
        const vec2 corners[3] = vec2[3](vec2(-1, -1), vec2(3, -1), vec2(-1, 3));
        void main() { gl_Position = vec4(corners[gl_VertexID], 0, 1); }
        GLSL;
    private const PRESENT_FRAGMENT = <<<'GLSL'
        #version 410 core
        uniform sampler2DRect metalColor;
        uniform sampler2DRect metalDepth;
        uniform float height;
        uniform bool copyDepth;
        out vec4 color;
        void main() {
            vec2 pixel = vec2(gl_FragCoord.x, height - gl_FragCoord.y);
            color = texture(metalColor, pixel);
            gl_FragDepth = 1.0;
            if (copyDepth) {
                vec3 packedDepth = texture(metalDepth, pixel).rgb;
                gl_FragDepth = dot(round(packedDepth * 255.0), vec3(65536, 256, 1)) / 16777215.0;
            }
        }
        GLSL;

    private FFI $bridge;
    private ?CData $handle = null;
    private CData $errorBuffer;
    private string $shader;
    /** @var SplObjectStorage<Mesh|Skin3D, array{CData, list<\GL\Math\Vec4>}> */
    private SplObjectStorage $meshes;
    /** @var array<string, array{?CData, ?string, int}> */
    private array $textures = [];
    /** @var array<string, ?CData> Translated material pipelines and cached compatibility failures. */
    private array $materials = [];
    private int $presentProgram;
    private int $presentVao;
    private int $presentHeight;
    private int $presentDepth;
    private ?Renderer $fallback = null;
    private ?string $fallbackReason = null;
    private ?string $failure = null;
    private ?string $textureError = null;
    private ?PostProcessing $post = null;
    private ?ParticlePass $particles = null;
    private ?SdfProbeCache $sdfgi = null;
    private ?RayShadowScene $rayShadows = null;
    private int $rayMeshVersion = -1;
    private ?FloatBuffer $rayInstances = null;
    /** @var array{array, Mat4}|null */
    private ?array $shadowCache = null;
    private int $drawCalls = 0;
    private int $triangles = 0;

    public function __construct()
    {
        if (!class_exists(FFI::class)) {
            throw new RuntimeException('Metal requires the PHP FFI extension.');
        }
        $this->bridge = FFI::cdef(file_get_contents(__DIR__ . '/Bridge.h'), MetalLibrary::path());
        $this->errorBuffer = $this->bridge->new('char[8192]');
        $this->meshes = new SplObjectStorage();
        $this->presentProgram = Renderer::createProgram(self::PRESENT_VERTEX, self::PRESENT_FRAGMENT);
        glGenVertexArrays(1, $vao);
        $this->presentVao = $vao;
        glUseProgram($this->presentProgram);
        glUniform1i(glGetUniformLocation($this->presentProgram, 'metalColor'), 0);
        glUniform1i(glGetUniformLocation($this->presentProgram, 'metalDepth'), 1);
        $this->presentHeight = glGetUniformLocation($this->presentProgram, 'height');
        $this->presentDepth = glGetUniformLocation($this->presentProgram, 'copyDepth');

        $this->shader = str_replace('/* PGE_RAY_SHADOWS */', RayShadowBvh::SHADER, file_get_contents(__DIR__ . '/Scene.metal'));
        $this->handle = $this->bridge->pge_metal_create($this->shader, $this->errorBuffer, FFI::sizeof($this->errorBuffer));
        if ($this->handle === null) {
            glDeleteProgram($this->presentProgram);
            glDeleteVertexArrays(1, $this->presentVao);
            throw new RuntimeException(FFI::string($this->errorBuffer));
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    private function close(): void
    {
        if ($this->handle === null) {
            return;
        }
        foreach ($this->meshes as $resource) {
            $this->bridge->pge_metal_release($this->meshes[$resource][0]);
        }
        foreach ($this->textures as [$texture]) {
            if ($texture !== null) {
                $this->bridge->pge_metal_release($texture);
            }
        }
        foreach ($this->materials as $pipeline) {
            if ($pipeline !== null) {
                $this->bridge->pge_metal_release($pipeline);
            }
        }
        $this->bridge->pge_metal_destroy($this->handle);
        $this->handle = null;
        $this->textures = [];
        $this->materials = [];
        $this->meshes = new SplObjectStorage();
        $this->shadowCache = null;
        $this->sdfgi = null;
        $this->rayShadows = null;
        $this->rayInstances = null;
        glDeleteProgram($this->presentProgram);
        glDeleteVertexArrays(1, $this->presentVao);
    }

    public function fallbackReason(): ?string
    {
        return $this->fallbackReason;
    }

    public function shaderError(bool $includeFallback = true): ?string
    {
        return $this->fallbackReason === null ? null
            : ($this->fallback->shaderError() ?? ($includeFallback ? $this->fallbackReason : null));
    }

    public function textureError(): ?string
    {
        return $this->fallbackReason === null ? $this->textureError : $this->fallback->textureError();
    }

    public function drawStats(): array
    {
        return $this->fallbackReason === null ? [$this->drawCalls, $this->triangles] : $this->fallback->drawStats();
    }

    public function draw(Scene $scene, array $views, float $time, int $width, int $height): void
    {
        $this->fallbackReason = $this->failure ?? $this->compatibilityReason($scene);
        if ($this->fallbackReason === null) {
            try {
                $this->drawMetal($scene, $views, $time, $width, $height);
                return;
            } catch (RuntimeException $error) {
                $this->fallbackReason = $this->failure = 'Metal switched to OpenGL. ' . $error->getMessage();
                $this->close();
                glBindFramebuffer(GL_FRAMEBUFFER, 0);
            }
        }
        $this->fallback ??= new Renderer();
        $this->fallback->draw($scene, $views, $time, $width, $height);
    }

    private function compatibilityReason(Scene $scene): ?string
    {
        $active = [];
        $unsupported = false;
        foreach ($scene->entities() as $entity) {
            $source = $entity->mesh !== null ? $entity->material?->shader() : null;
            if ($source === null || isset($active[$source])) {
                continue;
            }
            $active[$source] = true;
            if (!array_key_exists($source, $this->materials)) {
                $shader = self::materialShader($source, $this->shader);
                $this->materials[$source] = $shader === null ? null : $this->bridge->pge_metal_material($this->handle, $shader);
            }
            $unsupported = $unsupported || $this->materials[$source] === null;
        }
        foreach (array_diff_key($this->materials, $active) as $source => $pipeline) {
            if ($pipeline !== null) {
                $this->bridge->pge_metal_release($pipeline);
            }
            unset($this->materials[$source]);
        }
        return $unsupported ? 'OpenGL active for an unsupported material shader' : null;
    }

    private static function materialShader(string $source, string $template): ?string
    {
        if (str_contains($source, "\0") || str_contains($source, '#')) {
            return null;
        }
        // Material snippets use the surface function arguments and GLSL vector operations.
        // The Metal compiler validates translated snippets before their pipeline is used.
        $tokens = [
            'vec2' => 'float2', 'vec3' => 'float3', 'vec4' => 'float4',
            'ivec2' => 'int2', 'ivec3' => 'int3', 'ivec4' => 'int4',
            'uvec2' => 'uint2', 'uvec3' => 'uint3', 'uvec4' => 'uint4',
            'mat2' => 'float2x2', 'mat3' => 'float3x3', 'mat4' => 'float4x4',
            'mod' => 'glslMod', 'dFdx' => 'dfdx', 'dFdy' => 'glslDdy', 'discard' => 'discard_fragment()',
        ];
        $pattern = '/\b(' . implode('|', array_keys($tokens)) . ')\b/';
        $translated = preg_replace_callback($pattern, static fn (array $match): string => $tokens[$match[0]], $source);
        $start = '/* PGE_SURFACE_BEGIN */';
        $end = '/* PGE_SURFACE_END */';
        $offset = strpos($template, $start);
        return $translated === null ? null : substr_replace($template, "\n" . $translated . "\n", $offset,
            strpos($template, $end) + strlen($end) - $offset);
    }

    /** @param list<ViewportProjection> $views */
    private function drawMetal(Scene $scene, array $views, float $time, int $width, int $height): void
    {
        $this->drawCalls = $this->triangles = 0;
        $this->textureError = null;
        $entities = $emitters = [];
        $positions = $directions = $colors = [];
        $blockers = [];
        $liveMeshes = $liveTextures = [];
        $lighting = $scene->lighting;
        $volume = $lighting?->lightingVolume();
        foreach ($scene->entities() as $entity) {
            if ($entity instanceof GPUParticles3D && $entity->amount > 0) {
                $emitters[] = $entity;
            } elseif ($entity instanceof Light3D && $entity->energy > 0.0 && count($colors) < 64) {
                $position = $entity->worldPosition();
                $direction = $entity->forwardDirection();
                $kind = match ($entity->kind) {
                    LightKind::Directional => 0.0,
                    LightKind::Omni => 1.0,
                    LightKind::Spot => 2.0,
                } + ($entity->limitToLightingVolume && $volume !== null ? 4.0 : 0.0);
                array_push($positions, $position->x, $position->y, $position->z, max(0.01, $entity->range));
                array_push($directions, $direction->x, $direction->y, $direction->z,
                    cos(deg2rad(max(1.0, min(89.0, $entity->spotAngle)))));
                array_push($colors, $entity->red * $entity->energy, $entity->green * $entity->energy, $entity->blue * $entity->energy, $kind);
            }
            if ($entity->mesh === null) {
                continue;
            }
            if ($entity->isInGroup(LocalLightOcclusion::GROUP)) {
                $blockers[] = $entity;
            }
            $skin = $entity instanceof SkinnedMesh3D ? $entity->skin : null;
            $joints = $entity instanceof SkinnedMesh3D ? $entity->jointMatrices($scene) : [];
            $model = $entity->modelMatrix();
            $center = $entity instanceof MeshInstance3D ? $entity->worldPosition() : null;
            $entities[] = [$entity, $model, $center, $skin, $joints];
            $liveMeshes[spl_object_id($skin ?? $entity->mesh)] = true;
            if ($entity instanceof MeshInstance3D) {
                foreach ($entity->lods() as [, $lod]) {
                    $liveMeshes[spl_object_id($lod)] = true;
                }
            }
            if (($path = $entity->material?->albedoTexturePath) !== null) {
                $liveTextures[$path] = true;
            }
        }
        $lightCount = intdiv(count($colors), 4);
        $lights = [...array_pad($positions, 64, 0.0), ...array_pad($directions, 64, 0.0), ...array_pad($colors, 64, 0.0)];
        [$blockerCount, $blockerRows, $blockerMasks] = LocalLightOcclusion::build($blockers, $positions, $colors);
        $blockerUniforms = pack('f*', $blockerCount, 0, 0, 0,
            ...array_pad($blockerRows, 12 * LocalLightOcclusion::MAX_BLOCKERS, 0.0),
            ...array_pad($blockerMasks, LocalLightOcclusion::MAX_BLOCKERS, 0.0));
        $raySettings = $this->updateRayShadows($scene, RayShadowScene::view($views), $positions, $colors);

        $time = $scene->effectTime ?? $time;
        $postActive = PostProcessing::enabled($lighting, $views);
        $displayViewport = null;
        $first = $views[0] ?? null;
        if ($postActive && count($views) === 1 && $first->cameraEffect === CameraEffect::Psx
            && $first->bounds->pixels === [0, 0, $width, $height] && $height > PostProcessing::PSX_HEIGHT) {
            $displayViewport = $first->bounds->pixels;
            $width = max(1, (int) round($width * PostProcessing::PSX_HEIGHT / $height));
            $height = PostProcessing::PSX_HEIGHT;
            $bounds = $first->bounds;
            $views = [$first->withBounds(new ViewportBounds(0, 0, $bounds->width, $bounds->height,
                [$bounds->width, $bounds->height, $width, $height]))];
        }
        $copyDepth = $postActive || $emitters !== [];
        if (!$this->bridge->pge_metal_begin($this->handle, $width, $height, (int) $copyDepth, $this->errorBuffer, FFI::sizeof($this->errorBuffer))) {
            throw new RuntimeException(FFI::string($this->errorBuffer));
        }

        $sun = $lighting?->sunDirection() ?? new Vec3(0, 1, 0);
        $shadowDistance = count($views) === 1 && $views[0]->kind === ViewportKind::Perspective
            ? ($lighting?->shadowDistance ?? 0.0) : 0.0;
        $lightMatrix = $lighting?->enabled && $lighting->shadows && $lighting->shadowStrength > 0.0 && $lighting->sunIntensity > 0.0
            ? $this->drawShadows($entities, $views, $sun, $shadowDistance) : null;
        if ($lightMatrix === null) {
            $this->shadowCache = null;
        }
        $sdfView = SdfProbeCache::view($views, $lighting);
        if ($sdfView === null) {
            $this->sdfgi?->clear();
        } else {
            $this->bakeSdfgi($scene, $sdfView, $sun, $lightMatrix, $shadowDistance, $lightCount, $lights, $blockerUniforms);
        }
        $this->bridge->pge_metal_begin_scene($this->handle);
        if ($lighting?->enabled) {
            [$blendPath, $weight] = $lighting->skyBlend() ?? [null, 0.0];
            $skyPath = $lighting->skyImagePath;
            foreach ([$skyPath, $blendPath] as $path) {
                if ($path !== null) {
                    $liveTextures['sky:' . $path] = true;
                }
            }
            [$primary, $primaryMode] = $this->texture($skyPath, sky: true);
            [$blend, $blendMode] = $this->texture($blendPath, sky: true);
            $this->bridge->pge_metal_sky($this->handle, $primary, $primaryMode, $blend, $blendMode, $weight);
        }
        foreach ($views as $view) {
            $perspective = $view->kind === ViewportKind::Perspective;
            $viewProjection = $view->matrix;
            [$x, $bottom, $w, $h] = $view->bounds->pixels;
            $uniforms = self::viewUniforms($view, $lighting, $sun, $lightMatrix, $shadowDistance, $lightCount, $lights,
                $postActive, $perspective ? $this->sdfgi?->bakedOrigin() : null) . $blockerUniforms
                . pack('f*', ...($perspective ? $raySettings : RayShadowScene::OFF));
            $this->bridge->pge_metal_view($this->handle, $x, $height - $bottom - $h, $w, $h, $uniforms, $time);
            $grid = $scene->showGrid && $view->showGrid;
            if (!$perspective && $grid) {
                $this->background(grid: true);
            }
            foreach ($entities as [$entity, $model, $center, $skin, $joints]) {
                $mesh = $entity instanceof MeshInstance3D
                    ? $entity->meshAtDistance(Vec3::distance($center, $view->eye)) : $entity->mesh;
                if ($mesh === null) {
                    continue;
                }
                $transform = $viewProjection * $model;
                [$buffer, $corners] = $this->geometry($mesh, $skin);
                if (Frustum::intersects($transform, $corners, $joints)) {
                    $this->drawMesh($mesh, $buffer, $entity->material, $model, $transform, $joints);
                }
            }
            if ($perspective && $lighting?->enabled) {
                $this->background(grid: false);
            }
            if ($perspective && $grid) {
                $this->background(grid: true);
            }
        }
        if (!$this->bridge->pge_metal_finish($this->handle, $this->errorBuffer, FFI::sizeof($this->errorBuffer))) {
            throw new RuntimeException(FFI::string($this->errorBuffer));
        }
        if ($copyDepth) {
            ++$this->drawCalls;
            ++$this->triangles;
        }

        $this->composite($views, $lighting, $emitters, $time, $width, $height, $postActive, $copyDepth, $displayViewport);
        $this->releaseUnused($liveMeshes, $liveTextures);
    }

    private function bakeSdfgi(Scene $scene, ViewportProjection $view, Vec3 $sun, ?Mat4 $shadow, float $shadowDistance,
        int $lightCount, array $lights, string $blockerUniforms): void
    {
        $lighting = $scene->lighting;
        $cache = $this->sdfgi ??= new SdfProbeCache();
        $field = $cache->update($scene, $view->eye, $lighting->sdfgiRange);
        if ($field !== null && !$this->bridge->pge_metal_sdf_upload($this->handle, $field->distanceAndAlbedo->dump(),
            $field->normalAndEmission->dump(), SignedDistanceField::SIZE, SdfProbeCache::PROBE_SIZE)) {
            $cache->clear();
            $this->textureError = 'Metal SDFGI could not allocate its textures.';
            return;
        }
        $stamp = SdfProbeCache::lightingStamp($lighting, $sun, $shadow !== null, [$lightCount, $lights, $blockerUniforms]);
        $face = $cache->nextFace($stamp);
        if ($face !== null) {
            $uniforms = self::viewUniforms($view, $lighting, $sun, $shadow, $shadowDistance, $lightCount, $lights,
                false, $cache->origin()) . $blockerUniforms . pack('f*', ...RayShadowScene::OFF);
            $this->bridge->pge_metal_sdf_bake($this->handle, $uniforms, $face);
            $cache->finishFace();
        }
    }

    private function updateRayShadows(Scene $scene, ?ViewportProjection $view, array $positions, array $colors): array
    {
        if ($view === null || !RayShadowScene::enabled($scene->lighting) || $positions === []) {
            return RayShadowScene::OFF;
        }
        $this->rayShadows ??= new RayShadowScene();
        [$settings, $meshes, $instances, $version] = $this->rayShadows->update($scene, $view->eye, $positions, $colors);
        if ($instances === null) {
            return RayShadowScene::OFF;
        }
        foreach ([$meshes, $instances] as $index => $data) {
            if ($index === 0 ? $this->rayMeshVersion !== $version : $this->rayInstances !== $instances) {
                $bytes = $data->dump();
                if (!$this->bridge->pge_metal_ray_upload($this->handle, $index, $bytes, strlen($bytes))) {
                    $this->textureError = 'Metal could not allocate the ray-traced shadow buffers.';
                    return RayShadowScene::OFF;
                }
            }
        }
        $this->rayMeshVersion = $version;
        $this->rayInstances = $instances;
        return $settings;
    }

    private function drawShadows(array $entities, array $views, Vec3 $sun, float $distance): ?Mat4
    {
        $casters = $bounds = [];
        $stamp = $distance > 0 ? null : [$sun->x, $sun->y, $sun->z];
        foreach ($entities as [$entity, $model, $center, $skin, $joints]) {
            if ($entity instanceof MeshInstance3D) {
                $visible = false;
                foreach ($views as $view) {
                    if ($entity->visibleAtDistance(Vec3::distance($center, $view->eye))) {
                        $visible = true;
                        break;
                    }
                }
                if (!$visible) {
                    continue;
                }
            }
            [$buffer, $corners] = $this->geometry($entity->mesh, $skin);
            $bounds[] = [$model, $corners, $joints];
            $casters[] = [$entity->mesh, $buffer, $model, $corners, $joints];
            if ($joints !== []) {
                $stamp = null;
            }
            if ($stamp !== null) {
                $stamp[] = [$entity, $entity->transformRevision()];
            }
        }
        if ($casters === []) {
            return null;
        }
        if ($stamp !== null && $this->shadowCache !== null && $stamp === $this->shadowCache[0]) {
            return $this->shadowCache[1];
        }
        $light = SunShadowProjection::make($sun, $bounds, $views[0]->eye ?? null, $distance, 2048);
        $this->bridge->pge_metal_begin_shadows($this->handle);
        foreach ($casters as [$mesh, $buffer, $model, $corners, $joints]) {
            $transform = $light * $model;
            if ($distance <= 0.0 || Frustum::intersects($transform, $corners, $joints)) {
                $this->drawMesh($mesh, $buffer, null, $model, $transform, $joints);
            }
        }
        $this->shadowCache = $stamp === null ? null : [$stamp, $light];
        return $light;
    }

    private function background(bool $grid): void
    {
        $this->bridge->pge_metal_background($this->handle, (int) $grid);
        ++$this->drawCalls;
        ++$this->triangles;
    }

    private function geometry(Mesh $mesh, ?Skin3D $skin): array
    {
        $key = $skin ?? $mesh;
        if (!isset($this->meshes[$key])) {
            $vertices = pack('f*', ...($skin?->vertexData() ?? $mesh->vertices));
            $uvs = $mesh->texcoords === null ? null : pack('f*', ...$mesh->texcoords);
            $stride = Mesh::COMPONENTS_PER_VERTEX + ($skin !== null ? 8 : 0);
            $count = intdiv(count($mesh->vertices), Mesh::COMPONENTS_PER_VERTEX);
            $buffer = $this->bridge->pge_metal_mesh($this->handle, $vertices, $uvs, $count, $stride);
            if ($buffer === null) {
                throw new RuntimeException('Could not upload a mesh to Metal.');
            }
            $this->meshes[$key] = [$buffer, iterator_to_array($mesh->boundsCorners(), false)];
        }
        return $this->meshes[$key];
    }

    /** @return array{?CData, int} Texture and panorama mode. */
    private function texture(?string $path, bool $sky = false): array
    {
        if ($path === null) {
            return [null, 0];
        }
        $key = $sky ? 'sky:' . $path : $path;
        if (!isset($this->textures[$key])) {
            try {
                $image = $sky ? TextureImage::loadSky($path) : TextureImage::load($path);
                $bytes = $image->buffer();
                $mode = $sky ? ($bytes instanceof FloatBuffer ? 2 : 1) : 0;
                $texture = $this->bridge->pge_metal_texture($this->handle, $bytes->dump(), $image->width(), $image->height(), $mode);
                if ($texture === null) {
                    throw new RuntimeException('Could not upload the image to Metal.');
                }
                $this->textures[$key] = [$texture, null, $mode];
            } catch (RuntimeException $exception) {
                $this->textures[$key] = [null, ($sky ? 'Sky ' : 'Texture ') . basename($path) . ' - ' . $exception->getMessage(), 0];
            }
        }
        [$texture, $error, $mode] = $this->textures[$key];
        $this->textureError ??= $error;
        return [$texture, $mode];
    }

    private function drawMesh(Mesh $mesh, CData $buffer, ?Material3D $material, Mat4 $model, Mat4 $transform, array $joints): void
    {
        [$texture] = $this->texture($material?->albedoTexturePath);
        $textureMode = $texture === null ? 0 : ($material->albedoTextureClamp ? 2 : 1);
        [$x, $y, $z] = $mesh->minimum;
        [$maxX, $maxY, $maxZ] = $mesh->maximum;
        $uniforms = self::matrix($model) . self::matrix($transform) . pack('f*',
            ...[...($material?->albedo ?? [1, 1, 1]), (int) ($material !== null),
                $material?->roughness ?? 1.0, $material?->metallic ?? 0.0, $material?->emission ?? 0.0, (int) ($mesh->texcoords !== null),
                ...($material?->albedoUvTransform ?? Material3D::DEFAULT_UV_TRANSFORM),
                $x, $y, $z, $textureMode, $maxX - $x, $maxY - $y, $maxZ - $z, count($joints)]);
        $jointBytes = $joints === [] ? null : implode('', array_map(self::matrix(...), $joints));
        $pipeline = $this->materials[$material?->shader() ?? ''] ?? null;
        $this->bridge->pge_metal_draw($this->handle, $buffer, $texture, $pipeline, $uniforms, $jointBytes, count($joints));
        ++$this->drawCalls;
        $this->triangles += intdiv(count($mesh->vertices), 3 * Mesh::COMPONENTS_PER_VERTEX);
    }

    private static function viewUniforms(ViewportProjection $view, ?GlobalLighting $lighting, Vec3 $sun, ?Mat4 $shadow,
        float $shadowDistance, int $lightCount, array $lights, bool $post, ?array $sdfOrigin): string
    {
        $enabled = $lighting?->enabled ?? false;
        $eye = $view->eye;
        $axis = $view->kind->gridNormalAxis() + ($view->kind === ViewportKind::Perspective ? 0 : 4);
        $ambient = $enabled ? $lighting->ambientIntensity : 0.0;
        $sky = $lighting?->skyColor ?? [0, 0, 0];
        [$volume, $brightness] = $lighting?->lightingVolume() ?? [null, 1.0];
        $minimum = $volume?->minimum ?? new Vec3();
        $maximum = $volume?->maximum ?? new Vec3();
        return self::matrix(Mat4::inverted($view->matrix)) . self::matrix($shadow ?? new Mat4()) . pack('f*', ...[
            $eye->x, $eye->y, $eye->z, $axis,
            $sun->x, $sun->y, $sun->z, $shadowDistance,
            ...self::lightColor($lighting?->sunColor ?? [0, 0, 0], $enabled ? $lighting->sunIntensity : 0.0), $enabled ? $lighting->specular : 0.5,
            ...self::lightColor($sky, $ambient), $enabled ? $lighting->exposure : 0.0,
            ...self::lightColor($lighting?->groundColor ?? [0, 0, 0], $ambient), $lighting?->shadowStrength ?? 0.0,
            ...$sky, $lighting?->shadowSoftness ?? 0.0,
            $minimum->x, $minimum->y, $minimum->z, (int) ($volume !== null && ($enabled || $lightCount > 0)),
            $maximum->x, $maximum->y, $maximum->z, $brightness,
            (int) $enabled, $lightCount, (int) ($shadow !== null), (int) $post,
            ...($sdfOrigin ?? [0.0, 0.0, 0.0, 1.0]),
            $sdfOrigin !== null ? min(1.0, $lighting->sdfgiStrength) : 0.0, SignedDistanceField::SIZE, 0.0, 0.0,
            ...$lights,
        ]);
    }

    private static function lightColor(array $color, float $strength): array
    {
        return [$color[0] * $strength, $color[1] * $strength, $color[2] * $strength];
    }

    private static function matrix(Mat4 $matrix): string
    {
        $values = [];
        for ($i = 0; $i < 16; ++$i) {
            $values[] = $matrix[$i];
        }
        return pack('f*', ...$values);
    }

    private function composite(array $views, ?GlobalLighting $lighting, array $emitters, float $time, int $width, int $height,
        bool $postActive, bool $copyDepth, ?array $displayViewport): void
    {
        glDisable(GL_SCISSOR_TEST);
        glDisable(GL_BLEND);
        glColorMask(true, true, true, true);
        glDepthMask(true);
        if ($postActive) {
            $this->post ??= new PostProcessing();
            $this->post->begin($width, $height);
        }
        glViewport(0, 0, $width, $height);
        glEnable(GL_DEPTH_TEST);
        glClear(GL_STENCIL_BUFFER_BIT);
        glDepthFunc(GL_ALWAYS);
        glUseProgram($this->presentProgram);
        glBindVertexArray($this->presentVao);
        glUniform1f($this->presentHeight, $height);
        glUniform1i($this->presentDepth, (int) $copyDepth);
        glActiveTexture(GL_TEXTURE0);
        glBindTexture(GL_TEXTURE_RECTANGLE, $this->bridge->pge_metal_output($this->handle, 0));
        glActiveTexture(GL_TEXTURE1);
        glBindTexture(GL_TEXTURE_RECTANGLE, $this->bridge->pge_metal_output($this->handle, $copyDepth ? 1 : 0));
        glDrawArrays(GL_TRIANGLES, 0, 3);
        $this->bridge->pge_metal_mark_presented($this->handle);
        glBindTexture(GL_TEXTURE_RECTANGLE, 0);
        glActiveTexture(GL_TEXTURE0);
        glBindTexture(GL_TEXTURE_RECTANGLE, 0);
        glDepthFunc(GL_LESS);
        ++$this->drawCalls;
        ++$this->triangles;

        if ($emitters !== []) {
            $this->particles ??= new ParticlePass();
            foreach ($views as $view) {
                glViewport(...$view->bounds->pixels);
                $this->particles->draw($emitters, $view, $time, $postActive, $lighting?->lightingVolume());
                $this->drawCalls += count($emitters);
            }
        }
        if ($postActive) {
            $this->post->composite($views, $lighting, $time, $displayViewport);
            $passes = count($views) + (int) ($displayViewport !== null);
            $this->drawCalls += $passes;
            $this->triangles += $passes;
        }
    }

    private function releaseUnused(array $meshIds, array $texturePaths): void
    {
        $unused = [];
        foreach ($this->meshes as $mesh) {
            if (!isset($meshIds[spl_object_id($mesh)])) {
                $unused[] = $mesh;
            }
        }
        foreach ($unused as $mesh) {
            $this->bridge->pge_metal_release($this->meshes[$mesh][0]);
            unset($this->meshes[$mesh]);
        }
        foreach (array_diff_key($this->textures, $texturePaths) as $path => [$texture]) {
            if ($texture !== null) {
                $this->bridge->pge_metal_release($texture);
            }
            unset($this->textures[$path]);
        }
    }
}
