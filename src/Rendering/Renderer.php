<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GameEngine\Scene\CameraEffect;
use GameEngine\Scene\Entity;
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
use GL\Buffer\UByteBuffer;
use GL\Math\Mat4;
use GL\Math\Vec3;
use GL\Math\Vec4;
use RuntimeException;
use SplObjectStorage;

/** @internal Renders a scene inside the active OpenGL context. */
final class Renderer implements SceneRenderer
{
    public const SURFACE_TEMPLATE = <<<'GLSL'
        vec3 surface(vec3 albedo, vec3 world, vec3 normal, float time) {
            return albedo;
        }
        GLSL;
    private const SKINNING = "\n#define MAX_JOINTS " . Skin3D::MAX_JOINTS . "\n" . <<<'GLSL'
        layout(location = 2) in vec4 jointIndices;
        layout(location = 3) in vec4 jointWeights;
        uniform bool skinEnabled;
        uniform mat4 skinJoints[MAX_JOINTS];
        vec4 vertexPosition(vec3 bindPosition) {
            vec4 p = vec4(bindPosition, 1.0);
            if (!skinEnabled || dot(jointWeights, vec4(1.0)) <= 0.0) return p;
            ivec4 j = ivec4(jointIndices);
            return skinJoints[j.x] * p * jointWeights.x + skinJoints[j.y] * p * jointWeights.y
                + skinJoints[j.z] * p * jointWeights.z + skinJoints[j.w] * p * jointWeights.w;
        }
        GLSL;
    private const GEOMETRY_VERTEX_SHADER = "#version 410 core\n" . self::SKINNING . "\n" . <<<'GLSL'
        layout(location = 0) in vec3 position;
        layout(location = 1) in vec3 color;
        layout(location = 4) in vec2 texcoord;
        uniform mat4 transform;
        uniform mat4 model;
        out vec3 vertexColor;
        out vec3 worldPosition;
        out vec3 meshPosition;
        out vec2 meshUv;

        void main() {
            vec4 p = vertexPosition(position);
            gl_Position = transform * p;
            vertexColor = color;
            worldPosition = (model * p).xyz;
            meshPosition = position;
            meshUv = texcoord;
        }
        GLSL;
    private const SHADOW_SIZE = 2048;
    private const MAX_SCENE_LIGHTS = 16;
    private const RAY_MESH_UNIT = 7;
    private const LIGHT_UNIFORMS = [
        'lightingEnabled', 'shadowEnabled', 'shadowMap', 'lightViewProjection', 'sunDirection', 'sunLight',
        'skyLight', 'groundLight', 'shadowStrength', 'shadowSoftness', 'shadowDistance', 'specular', 'exposure', 'eyePosition',
        'sceneLightCount', 'sceneLightPositions[0]', 'sceneLightDirections[0]', 'sceneLightColors[0]',
        'lightingVolumeMin', 'lightingVolumeMax', 'sdfIrradiance', 'sdfOriginCell', 'sdfgiStrength',
        'lightBlockerCount', 'lightBlockerRows[0]', 'lightBlockerMasks[0]',
        'rayMeshes', 'rayInstances', 'rayShadow',
    ];
    private const VIEW_RAY_VERTEX_SHADER = <<<'GLSL'
        uniform mat4 viewProjection;
        #ifdef GRID_PLANE
        uniform int normalAxis;
        #endif
        out vec3 nearPoint;
        out vec3 farPoint;

        const vec2 corners[3] = vec2[3](vec2(-1, -1), vec2(3, -1), vec2(-1, 3));

        void main() {
            vec2 clip = corners[gl_VertexID];
            mat4 inverseViewProjection = inverse(viewProjection);
            vec4 nearWorld = inverseViewProjection * vec4(clip, -1.0, 1.0);
            vec4 farWorld = inverseViewProjection * vec4(clip, 1.0, 1.0);
            nearPoint = nearWorld.xyz / nearWorld.w;
            farPoint = farWorld.xyz / farWorld.w;

            #ifdef GRID_PLANE
            // The grid lies where its selected world coordinate is zero. Solve its clip-space equation
            // at each vertex so the rasterizer clips and depth-tests the grid.
            vec4 plane = vec4(inverseViewProjection[0][normalAxis], inverseViewProjection[1][normalAxis],
                inverseViewProjection[2][normalAxis], inverseViewProjection[3][normalAxis]);
            if (abs(plane.z) < 1e-12) {
                gl_Position = vec4(2.0, 2.0, 2.0, 1.0);
                return;
            }
            float depth = -(dot(plane.xy, clip) + plane.w) / plane.z;
            gl_Position = vec4(clip, depth, 1.0);
            #else
            gl_Position = vec4(clip, 1.0, 1.0);
            #endif
        }
        GLSL;
    private const TONE_MAPPING_SHADER = <<<'GLSL'
        vec3 toneMap(vec3 hdr) {
            vec3 mapped = (hdr * (2.51 * hdr + 0.03)) / (hdr * (2.43 * hdr + 0.59) + 0.14);
            return pow(clamp(mapped, 0.0, 1.0), vec3(1.0 / 2.2));
        }
        GLSL;
    private const LIGHTING_SHADER = self::TONE_MAPPING_SHADER . "\n#define MAX_SCENE_LIGHTS " . self::MAX_SCENE_LIGHTS
        . "\n#define MAX_LIGHT_BLOCKERS " . LocalLightOcclusion::MAX_BLOCKERS . "\n#ifdef RAY_TRACED_SHADOWS\n"
        . RayShadowBvh::SHADER . "\n#endif\n" . <<<'GLSL'
        uniform bool lightingEnabled;
        uniform bool shadowEnabled;
        uniform sampler2DShadow shadowMap;
        uniform mat4 lightViewProjection;
        uniform vec3 sunDirection;
        uniform vec3 sunLight;
        uniform vec3 skyLight;
        uniform vec3 groundLight;
        uniform float shadowStrength;
        uniform float shadowSoftness;
        uniform float shadowDistance;
        uniform float specular;
        uniform float exposure;
        uniform vec3 eyePosition;
        uniform int sceneLightCount;
        uniform vec4 sceneLightPositions[MAX_SCENE_LIGHTS];
        uniform vec4 sceneLightDirections[MAX_SCENE_LIGHTS];
        uniform vec4 sceneLightColors[MAX_SCENE_LIGHTS];
        uniform vec4 lightingVolumeMin;
        uniform vec4 lightingVolumeMax;
        uniform int lightBlockerCount;
        uniform vec4 lightBlockerRows[MAX_LIGHT_BLOCKERS * 3];
        uniform float lightBlockerMasks[MAX_LIGHT_BLOCKERS];
        uniform vec4 rayShadow;

        bool insideLightingVolume(vec3 world) {
            return lightingVolumeMin.w > 0.0 && all(greaterThanEqual(world, lightingVolumeMin.xyz))
                && all(lessThanEqual(world, lightingVolumeMax.xyz));
        }

        bool localLightBlocked(vec3 start, vec3 end, int light) {
            uint bit = 1u << uint(light);
            for (int i = 0; i < lightBlockerCount; ++i) {
                if ((uint(lightBlockerMasks[i]) & bit) == 0u) continue;
                vec4 x = lightBlockerRows[i * 3];
                vec4 y = lightBlockerRows[i * 3 + 1];
                vec4 z = lightBlockerRows[i * 3 + 2];
                vec3 origin = vec3(dot(x, vec4(start, 1)), dot(y, vec4(start, 1)), dot(z, vec4(start, 1)));
                vec3 delta = vec3(dot(x.xyz, end - start), dot(y.xyz, end - start), dot(z.xyz, end - start));
                vec3 inverse = mix(vec3(-1), vec3(1), step(vec3(0), delta)) / max(abs(delta), vec3(0.000001));
                vec3 a = (-1.0 - origin) * inverse, b = (1.0 - origin) * inverse;
                vec3 entry = min(a, b), exit = max(a, b);
                if (max(0.0, max(entry.x, max(entry.y, entry.z))) < min(1.0, min(exit.x, min(exit.y, exit.z)))) return true;
            }
            return false;
        }

        vec3 shadeSceneLights(vec3 world, vec3 normal, vec3 view, vec3 albedo, vec3 specularColor, float exponent, bool indoors) {
            vec3 light = vec3(0.0);
            #ifdef RAY_TRACED_SHADOWS
            float traceStrength = rayShadow.x > 0.0
                ? rayShadow.x * (1.0 - smoothstep(rayShadow.y * 0.85, rayShadow.y, distance(world, eyePosition))) : 0.0;
            #endif
            for (int i = 0; i < sceneLightCount; ++i) {
                vec4 position = sceneLightPositions[i];
                vec4 direction = sceneLightDirections[i];
                vec4 color = sceneLightColors[i];
                // The type is 0 to 2, plus 4 for a light limited to the volume.
                float kind = color.w;
                if (kind >= 4.0) {
                    if (!indoors) {
                        continue;
                    }
                    kind -= 4.0;
                }
                vec3 towardLight = -direction.xyz;
                float attenuation = 1.0;
                if (kind > 0.0) {
                    vec3 offset = position.xyz - world;
                    float distanceSquared = dot(offset, offset);
                    if (distanceSquared >= position.w * position.w) {
                        continue;
                    }
                    float distance = sqrt(distanceSquared);
                    float edge = 1.0 - distance / position.w;
                    attenuation = edge * edge / (1.0 + distanceSquared);
                    towardLight = offset / max(distance, 0.0001);
                    if (kind > 1.0) {
                        float cone = dot(-towardLight, direction.xyz);
                        attenuation *= smoothstep(direction.w, mix(direction.w, 1.0, 0.2), cone);
                    }
                }
                float diffuse = max(dot(normal, towardLight), 0.0);
                if (diffuse <= 0.0 || attenuation <= 0.0) {
                    continue;
                }
                if (kind > 0.0) {
                    bool traceLight = false;
                    #ifdef RAY_TRACED_SHADOWS
                    traceLight = traceStrength > 0.0 && (uint(rayShadow.z) & (1u << uint(i))) != 0u;
                    if (traceLight && rayShadowBlocked(world + normal * 0.004, position.xyz, int(rayShadow.w))) {
                        attenuation *= 1.0 - traceStrength;
                        if (attenuation <= 0.0) continue;
                    }
                    #endif
                    if (!traceLight && lightBlockerCount > 0
                        && localLightBlocked(world + towardLight * min(0.008, length(position.xyz - world) * 0.5), position.xyz, i)) {
                        continue;
                    }
                }
                vec3 halfway = towardLight + view;
                halfway /= max(length(halfway), 0.0001);
                float glint = pow(max(dot(normal, halfway), 0.0), exponent);
                light += color.rgb * attenuation * diffuse * (albedo + glint * specularColor);
            }
            return light;
        }

        float sunlightVisibility(vec3 world, float diffuse, bool soft) {
            if (!shadowEnabled || diffuse <= 0.0) {
                return 1.0;
            }

            float strength = shadowStrength;
            if (shadowDistance > 0.0) {
                float distanceToEye = distance(world, eyePosition);
                if (distanceToEye >= shadowDistance) {
                    return 1.0;
                }
                strength *= 1.0 - smoothstep(0.8 * shadowDistance, shadowDistance, distanceToEye);
            }
            vec3 uv = (lightViewProjection * vec4(world, 1.0)).xyz * 0.5 + 0.5;
            if (any(lessThan(uv, vec3(0.0))) || any(greaterThan(uv, vec3(1.0)))) {
                return 1.0;
            }
            uv.z -= mix(0.00022, 0.00006, diffuse);

            if (!soft || shadowSoftness <= 0.0) {
                return mix(1.0, texture(shadowMap, uv), strength);
            }
            vec2 spacing = (shadowSoftness * 4.0) / vec2(textureSize(shadowMap, 0));
            float visibility = 0.0;
            for (int y = -1; y <= 1; ++y) {
                for (int x = -1; x <= 1; ++x) {
                    visibility += texture(shadowMap, vec3(uv.xy + vec2(x, y) * spacing, uv.z));
                }
            }
            return mix(1.0, visibility / 9.0, strength);
        }

        float sunlightVisibility(vec3 world, float diffuse) {
            return sunlightVisibility(world, diffuse, true);
        }

        GLSL . SdfGlobalIllumination::SHADER . <<<'GLSL'

        vec3 illuminate(vec3 albedo, vec3 world, vec3 normal, float reflectivity) {
            float diffuse = max(dot(normal, sunDirection), 0.0);
            float visibility = sunlightVisibility(world, diffuse);
            vec3 ambient = mix(groundLight, skyLight, normal.y * 0.5 + 0.5);
            vec3 viewDirection = normalize(eyePosition - world);
            vec3 halfway = sunDirection + viewDirection;
            halfway /= max(length(halfway), 0.0001);
            float highlight = pow(max(dot(normal, halfway), 0.0), 48.0) * specular * reflectivity;
            vec3 baseColor = pow(clamp(albedo, 0.0, 1.0), vec3(2.2));
            bool indoors = insideLightingVolume(world);
            vec3 hdr = (baseColor * (ambient + sunLight * diffuse * visibility + evaluateSdfgi(world, normal))
                + sunLight * highlight * diffuse * visibility
                + shadeSceneLights(world, normal, viewDirection, baseColor, vec3(specular * reflectivity), 48.0, indoors)) * exp2(exposure);
            return toneMap(hdr * (indoors ? lightingVolumeMax.w : 1.0));
        }
        GLSL;
    private const MATERIAL_SHADER = <<<'GLSL'
        uniform bool materialEnabled;
        uniform bool albedoTextureEnabled;
        uniform bool meshUvEnabled;
        uniform vec4 albedoUvTransform;
        uniform sampler2D albedoImage;
        uniform vec3 meshMinimum;
        uniform vec3 meshSize;
        uniform bool writeReflectionMask;
        uniform vec3 materialAlbedo;
        uniform vec3 materialSettings;
        uniform float surfaceTime;

        vec2 boxUv(vec3 position) {
            vec3 point = (position - meshMinimum) / max(meshSize, vec3(0.000001));
            vec3 face = cross(dFdx(position), dFdy(position)) * (gl_FrontFacing ? 1.0 : -1.0);
            vec3 axis = abs(face);
            if (axis.x > axis.y && axis.x > axis.z) {
                return vec2(face.x > 0.0 ? 1.0 - point.z : point.z, point.y);
            }
            if (axis.y > axis.z) {
                return vec2(point.x, face.y > 0.0 ? 1.0 - point.z : point.z);
            }
            return vec2(face.z > 0.0 ? point.x : 1.0 - point.x, point.y);
        }

        vec3 shadeMaterial(vec3 albedo, vec3 world, vec3 normal) {
            float roughness = materialSettings.x;
            float metallic = materialSettings.y;
            float emission = materialSettings.z;
            vec3 linearAlbedo = pow(clamp(albedo, 0.0, 1.0), vec3(2.2));
            if (!lightingEnabled) {
                return emission > 0.0 ? toneMap(linearAlbedo * (1.0 + emission)) : albedo;
            }
            vec3 view = normalize(eyePosition - world);
            vec3 halfway = normalize(sunDirection + view + vec3(0.0, 0.0001, 0.0));
            float lambert = max(dot(normal, sunDirection), 0.0);
            float lit = sunlightVisibility(world, lambert) * lambert;
            vec3 ambient = mix(groundLight, skyLight, normal.y * 0.5 + 0.5);
            vec3 reflectDirection = reflect(-view, normal);
            float horizon = mix(reflectDirection.y * 0.5 + 0.5, 0.5, roughness);
            vec3 reflectedSky = mix(groundLight, skyLight, horizon);
            vec3 f0 = mix(vec3(0.04), linearAlbedo, metallic);
            vec3 fresnel = f0 + (1.0 - f0) * pow(1.0 - clamp(dot(normal, view), 0.0, 1.0), 5.0);
            float glint = pow(max(dot(normal, halfway), 0.0), mix(128.0, 4.0, roughness));
            vec3 diffuse = linearAlbedo * (1.0 - metallic) * (ambient + sunLight * lit + evaluateSdfgi(world, normal));
            vec3 reflection = fresnel * (reflectedSky + sunLight * glint * lit * (0.2 + specular));
            bool indoors = insideLightingVolume(world);
            vec3 extra = shadeSceneLights(world, normal, view, linearAlbedo * (1.0 - metallic),
                fresnel * (0.2 + specular), mix(128.0, 4.0, roughness), indoors);
            return toneMap((diffuse + reflection + extra + linearAlbedo * emission) * exp2(exposure)
                * (indoors ? lightingVolumeMax.w : 1.0));
        }
        GLSL;

    /** @var SplObjectStorage<Mesh|Skin3D, array{int, int, list<Vec4>, int, ?int}> */
    private SplObjectStorage $geometry;
    /** @var array<int, array<string, int>> */
    private array $lightingUniforms = [];

    private int $program;
    private int $whiteTexture;
    /** @var array<string, array{program: int, error: ?string}> */
    private array $surfacePrograms = [];
    /** @var array<string, array{texture: ?int, error: ?string}> */
    private array $albedoTextures = [];
    /** @var array<int, array<string, int>> */
    private array $surfaceUniforms = [];
    /** @var array<int, array<int, int>> */
    private array $jointLocations = [];
    private ?string $shaderError = null;
    private ?string $textureError = null;
    private ?PostProcessing $postProcessing = null;
    private ?SdfGlobalIllumination $sdfgi = null;
    /** @var array{int, ?FloatBuffer, ?FloatBuffer} */
    private array $lightBlockers = [0, null, null];
    private ?RayShadowScene $rayShadows = null;
    private array $rayShadowSettings = RayShadowScene::OFF;
    private ?array $rayTextures = null;
    private ?array $rayBuffers = null;
    private int $rayMeshVersion = -1;
    private ?FloatBuffer $rayInstances = null;
    private ?ParticlePass $particlePass = null;
    private ?int $viewportVertexArray = null;
    private ?int $skyProgram = null;
    /** @var array<string, int> */
    private array $skyUniforms = [];
    /** @var array<string, array{?array{int, bool}, ?string}> Texture ID with HDR flag, and any load error. */
    private array $skyImages = [];
    private ?int $gridProgram = null;
    private int $gridViewProjectionLocation;
    private int $gridNormalAxisLocation;
    private int $gridOrthographicLocation;
    private ?int $shadowFramebuffer = null;
    private int $shadowTexture;
    private int $shadowProgram;
    private int $shadowTransformLocation;
    /** @var array{array{float, float, float}, list<array{Entity, int}>, Mat4}|null */
    private ?array $staticShadowMap = null;
    private int $drawCalls = 0;
    private int $triangles = 0;

    public function __construct()
    {
        $this->program = self::makeSurfaceProgram(self::SURFACE_TEMPLATE);
        $this->geometry = new SplObjectStorage();
        $this->initializeShadowTexture();
        glGenTextures(1, $whiteTexture);
        glBindTexture(GL_TEXTURE_2D, $whiteTexture);
        glTexImage2D(GL_TEXTURE_2D, 0, GL_RGBA8, 1, 1, 0, GL_RGBA, GL_UNSIGNED_BYTE, new UByteBuffer([255, 255, 255, 255]));
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, GL_NEAREST);
        glBindTexture(GL_TEXTURE_2D, 0);
        $this->whiteTexture = $whiteTexture;
        glClearColor(0.055, 0.071, 0.10, 1.0);
    }

    private static function makeSurfaceProgram(string $surface): int
    {
        $fragmentSource = "#version 410 core\n#define RAY_TRACED_SHADOWS\n" . self::LIGHTING_SHADER . "\n" . self::MATERIAL_SHADER
            . "\n#line 1 1\n" . $surface . "\n#line 1 2\n" . <<<'GLSL'
            in vec3 vertexColor;
            in vec3 worldPosition;
            in vec3 meshPosition;
            in vec2 meshUv;
            out vec4 fragmentColor;

            void main() {
                // Derivatives give a flat world-space normal from the rendered geometry.
                vec3 normal = normalize(cross(dFdx(worldPosition), dFdy(worldPosition)));
                vec3 color;
                if (materialEnabled) {
                    vec3 albedo = materialAlbedo;
                    if (albedoTextureEnabled) {
                        vec2 uv = meshUvEnabled ? meshUv : boxUv(meshPosition);
                        albedo *= texture(albedoImage, uv * albedoUvTransform.xy + albedoUvTransform.zw).rgb;
                    }
                    color = shadeMaterial(surface(albedo, worldPosition, normal, surfaceTime), worldPosition, normal);
                } else {
                    color = lightingEnabled ? illuminate(vertexColor, worldPosition, normal, 1.0) : vertexColor;
                }
                float gloss = 1.0 - materialSettings.x;
                float reflectance = (0.04 + 0.96 * materialSettings.y) * gloss * gloss;
                float alpha = writeReflectionMask ? (materialEnabled ? reflectance : 0.0) : 1.0;
                fragmentColor = vec4(color, alpha);
            }
            GLSL;

        return self::createProgram(self::GEOMETRY_VERTEX_SHADER, $fragmentSource);
    }

    public static function checkSurfaceShader(string $source): void
    {
        glDeleteProgram(self::makeSurfaceProgram($source));
    }

    public function shaderError(): ?string
    {
        return $this->shaderError;
    }

    public function textureError(): ?string
    {
        return $this->textureError;
    }

    /** @param list<ViewportProjection> $views */
    public function draw(Scene $scene, array $views, float $time = 0.0, int $width = 0, int $height = 0): void
    {
        $this->drawCalls = $this->triangles = 0;
        $this->shaderError = $this->textureError = null;
        $draws = [];
        $emitters = [];
        $positions = $directions = $colors = [];
        $lightingVolume = $scene->lighting?->lightingVolume();
        $time = $scene->effectTime ?? $time;
        $activeMeshes = [];
        $activeShaders = [];
        $activeTextures = [];
        $blockers = [];
        foreach ($scene->entities() as $entity) {
            if ($entity instanceof GPUParticles3D && $entity->amount > 0) {
                $emitters[] = $entity;
            } elseif ($entity instanceof Light3D && $entity->energy > 0.0 && count($colors) < 4 * self::MAX_SCENE_LIGHTS) {
                $position = $entity->worldPosition();
                $direction = $entity->forwardDirection();
                $kind = match ($entity->kind) {
                    LightKind::Directional => 0.0,
                    LightKind::Omni => 1.0,
                    LightKind::Spot => 2.0,
                };
                if ($entity->limitToLightingVolume && $lightingVolume !== null) {
                    $kind += 4.0;
                }
                array_push($positions, $position->x, $position->y, $position->z, max(0.01, $entity->range));
                array_push($directions, $direction->x, $direction->y, $direction->z, cos(deg2rad(max(1.0, min(89.0, $entity->spotAngle)))));
                array_push($colors, $entity->red * $entity->energy, $entity->green * $entity->energy, $entity->blue * $entity->energy, $kind);
            }
            $mesh = $entity->mesh;
            if ($mesh === null) {
                continue;
            }
            if ($entity->isInGroup(LocalLightOcclusion::GROUP)) {
                $blockers[] = $entity;
            }
            $skin = $entity instanceof SkinnedMesh3D ? $entity->skin : null;
            $geometry = $this->retainGeometry($mesh, $skin, $activeMeshes);
            $instance = $entity instanceof MeshInstance3D ? $entity : null;
            foreach ($instance?->lods() ?? [] as [, $lod]) {
                $this->retainGeometry($lod, null, $activeMeshes);
            }
            $material = $entity->material;
            $program = $this->surfaceProgram($material?->shader(), $activeShaders);
            $joints = $entity instanceof SkinnedMesh3D ? $entity->jointMatrices($scene) : [];
            $texture = $this->retainTexture($material?->albedoTexturePath, $activeTextures);
            $draws[] = [$entity->modelMatrix(), $geometry, $material, $program, $joints, $instance,
                $instance?->worldPosition(), $texture, $mesh, $entity];
        }
        if (count($this->geometry) > count($activeMeshes)) {
            $this->releaseUnusedGeometry($activeMeshes);
        }
        foreach (array_diff_key($this->surfacePrograms, $activeShaders) as $key => ['program' => $program]) {
            if ($program !== $this->program) {
                glDeleteProgram($program);
                unset($this->lightingUniforms[$program], $this->surfaceUniforms[$program], $this->jointLocations[$program]);
            }
            unset($this->surfacePrograms[$key]);
        }
        foreach (array_diff_key($this->albedoTextures, $activeTextures) as $path => ['texture' => $texture]) {
            if ($texture !== null) {
                glDeleteTextures(1, $texture);
            }
            unset($this->albedoTextures[$path]);
        }

        // The overlay changes these states, so set them before each 3D pass.
        glEnable(GL_DEPTH_TEST);
        glDepthFunc(GL_LESS);
        glDepthMask(true);
        glDisable(GL_SCISSOR_TEST);
        glDisable(GL_BLEND);

        $lighting = $scene->lighting;
        $direction = $lighting?->sunDirection();
        $lightMatrix = null;
        $shadowDistance = count($views) === 1 && $views[0]->kind === ViewportKind::Perspective
            ? ($lighting?->shadowDistance ?? 0.0) : 0.0;
        if ($lighting !== null && $lighting->enabled && $lighting->shadows && $lighting->sunIntensity > 0.0
            && $lighting->shadowStrength > 0.0 && $draws !== []) {
            $casters = array_filter($draws, static function (array $draw) use ($views): bool {
                [, , , , , $instance, $center] = $draw;
                if ($instance === null) {
                    return true;
                }
                foreach ($views as $view) {
                    if ($instance->visibleAtDistance(Vec3::distance($center, $view->eye))) {
                        return true;
                    }
                }
                return false;
            });
            if ($casters !== []) {
                $lightMatrix = $this->drawShadows($casters, $direction, $views[0]->eye ?? null, $shadowDistance);
            }
        }
        if ($lightMatrix === null) {
            $this->staticShadowMap = null;
        }

        glActiveTexture(GL_TEXTURE1);
        glBindTexture(GL_TEXTURE_2D, $this->shadowTexture);
        glActiveTexture(GL_TEXTURE0);
        $this->updateSkyImages($lighting?->enabled ? $lighting : null);
        $lights = $colors === [] ? null
            : [intdiv(count($colors), 4), new FloatBuffer($positions), new FloatBuffer($directions), new FloatBuffer($colors)];
        [$blockerCount, $blockerRows, $blockerMasks] = LocalLightOcclusion::build($blockers, $positions, $colors);
        $this->lightBlockers = [$blockerCount, $blockerCount > 0 ? new FloatBuffer($blockerRows) : null,
            $blockerCount > 0 ? new FloatBuffer($blockerMasks) : null];
        $this->updateRayShadows($scene, RayShadowScene::view($views), $positions, $colors);
        $sdfView = SdfProbeCache::view($views, $lighting);
        if ($sdfView === null) {
            $this->sdfgi?->clear();
        } else {
            $this->sdfgi ??= new SdfGlobalIllumination();
            $this->sdfgi->update($scene, $sdfView->eye, $lighting->sdfgiRange);
            $stamp = SdfProbeCache::lightingStamp($lighting, $direction, $lightMatrix !== null,
                [$positions, $directions, $colors, $blockerRows, $blockerMasks]);
            if ($this->sdfgi->bake(self::LIGHTING_SHADER, $stamp, fn (int $program) =>
                $this->setLighting($program, $lighting, $sdfView->eye, $direction, $lightMatrix, $lights, $shadowDistance))) {
                ++$this->drawCalls;
                ++$this->triangles;
            }
            $this->sdfgi->bind();
        }
        $postActive = $width > 0 && $height > 0 && PostProcessing::enabled($lighting, $views);
        $displayViewport = null;
        $view = $views[0] ?? null;
        if ($postActive && count($views) === 1 && $view->cameraEffect === CameraEffect::Psx
            && $view->bounds->pixels === [0, 0, $width, $height] && $height > PostProcessing::PSX_HEIGHT) {
            $displayViewport = $view->bounds->pixels;
            $width = max(1, (int) round($width * PostProcessing::PSX_HEIGHT / $height));
            $height = PostProcessing::PSX_HEIGHT;
            $bounds = $view->bounds;
            $views = [$view->withBounds(new ViewportBounds(0, 0, $bounds->width, $bounds->height,
                [$bounds->width, $bounds->height, $width, $height]))];
        }
        if ($postActive) {
            $this->postProcessing ??= new PostProcessing();
            $this->postProcessing->begin($width, $height);
        }
        // The editor views occupy disjoint rectangles and share one cleared framebuffer.
        glClear(GL_COLOR_BUFFER_BIT | GL_DEPTH_BUFFER_BIT | GL_STENCIL_BUFFER_BIT);

        $particleLightingVolume = $lighting?->enabled || $lights !== null ? $lightingVolume : null;
        foreach ($views as $view) {
            $this->drawView($scene, $view, $direction, $lightMatrix, $draws, $time, $postActive, $lights, $shadowDistance);
            if ($emitters !== []) {
                $this->particlePass ??= new ParticlePass();
                $this->particlePass->draw($emitters, $view, $time, $postActive, $particleLightingVolume);
                $this->drawCalls += count($emitters);
            }
        }
        glBindTexture(GL_TEXTURE_2D, 0);
        if ($postActive) {
            $this->postProcessing->composite($views, $lighting, $time, $displayViewport);
            $passes = count($views) + (int) ($displayViewport !== null);
            $this->drawCalls += $passes;
            $this->triangles += $passes;
        }
    }

    /** @return array{int, int} */
    public function drawStats(): array
    {
        return [$this->drawCalls, $this->triangles];
    }

    /** @param list<array{Mat4, array{int, int, list<Vec4>, int, ?int}, ?Material3D, int, list<Mat4>, ?MeshInstance3D, ?Vec3, ?int, Mesh, Entity}> $draws */
    private function drawView(Scene $scene, ViewportProjection $view, ?Vec3 $direction, ?Mat4 $lightMatrix, array $draws, float $time, bool $postActive, ?array $lights, float $shadowDistance): void
    {
        glViewport(...$view->bounds->pixels);
        $lighting = $scene->lighting;
        $viewProjection = $view->matrix;
        $perspective = $view->kind === ViewportKind::Perspective;
        $showGrid = $scene->showGrid && $view->showGrid;
        if (!$perspective && $showGrid) {
            $this->drawGrid($view, $scene, $direction, $lightMatrix);
        }
        $previous = null;
        $boundTexture = null;
        $boundWrap = null;
        foreach ($draws as [$model, $geometry, $material, $program, $joints, $instance, $center, $texture, $mesh]) {
            if ($instance !== null) {
                $mesh = $instance->meshAtDistance(Vec3::distance($center, $view->eye));
                if ($mesh === null) {
                    continue;
                }
                $geometry = $this->geometry[$mesh];
            }
            [$vertexArray, $vertexCount, $corners] = $geometry;
            $transform = $viewProjection * $model;
            if (!Frustum::intersects($transform, $corners, $joints)) {
                continue;
            }
            $uniforms = $this->surfaceUniforms[$program] ??= self::uniforms($program,
                ['model', 'transform', 'materialEnabled', 'materialAlbedo', 'materialSettings', 'surfaceTime', 'writeReflectionMask', 'skinEnabled',
                    'albedoTextureEnabled', 'meshUvEnabled', 'albedoImage', 'albedoUvTransform', 'meshMinimum', 'meshSize']);
            if ($program !== $previous) {
                glUseProgram($program);
                $this->setLighting($program, $lighting, $view->eye, $direction, $lightMatrix, $lights, $shadowDistance,
                    withSdfgi: $perspective, withRayShadows: $perspective);
                glUniform1f($uniforms['surfaceTime'], $time);
                glUniform1i($uniforms['writeReflectionMask'], (int) $postActive);
                glUniform1i($uniforms['albedoImage'], 0);
                $previous = $program;
            }
            glUniform1i($uniforms['materialEnabled'], (int) ($material !== null));
            glUniform1i($uniforms['albedoTextureEnabled'], (int) ($texture !== null));
            $this->setSkin($program, $uniforms['skinEnabled'], $joints);
            if ($material !== null) {
                glUniform3f($uniforms['materialAlbedo'], ...$material->albedo);
                glUniform3f($uniforms['materialSettings'], $material->roughness, $material->metallic, $material->emission);
            }
            $nextTexture = $texture ?? $this->whiteTexture;
            $textureChanged = $boundTexture !== $nextTexture;
            if ($textureChanged) {
                glBindTexture(GL_TEXTURE_2D, $nextTexture);
                $boundTexture = $nextTexture;
            }
            if ($texture !== null) {
                $wrap = $material->albedoTextureClamp ? GL_CLAMP_TO_EDGE : GL_REPEAT;
                if ($textureChanged || $wrap !== $boundWrap) {
                    glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, $wrap);
                    glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_T, $wrap);
                    $boundWrap = $wrap;
                }
                glUniform1i($uniforms['meshUvEnabled'], (int) ($mesh->texcoords !== null));
                glUniform4f($uniforms['albedoUvTransform'], ...$material->albedoUvTransform);
                if ($mesh->texcoords === null) {
                    glUniform3f($uniforms['meshMinimum'], ...$mesh->minimum);
                    glUniform3f($uniforms['meshSize'], ...array_map(
                        static fn (float $max, float $min): float => $max - $min, $mesh->maximum, $mesh->minimum,
                    ));
                }
            }
            glBindVertexArray($vertexArray);
            glUniformMatrix4f($uniforms['model'], false, $model);
            glUniformMatrix4f($uniforms['transform'], false, $transform);
            glDrawArrays(GL_TRIANGLES, 0, $vertexCount);
            ++$this->drawCalls;
            $this->triangles += intdiv($vertexCount, 3);
        }

        if ($perspective) {
            if ($lighting !== null && $lighting->enabled) {
                $this->drawSky($viewProjection, $lighting, $direction);
            }
            if ($showGrid) {
                $this->drawGrid($view, $scene, $direction, $lightMatrix, $shadowDistance);
            }
        }
    }

    /** @param array<string, true> $active */
    private function surfaceProgram(?string $source, array &$active): int
    {
        if ($source === null) {
            return $this->program;
        }
        $key = hash('sha256', $source);
        $active[$key] = true;
        if (!isset($this->surfacePrograms[$key])) {
            try {
                $this->surfacePrograms[$key] = ['program' => self::makeSurfaceProgram($source), 'error' => null];
            } catch (RuntimeException $exception) {
                $this->surfacePrograms[$key] = ['program' => $this->program, 'error' => $exception->getMessage()];
            }
        }
        $entry = $this->surfacePrograms[$key];
        $this->shaderError ??= $entry['error'];
        return $entry['program'];
    }

    /** @param array<string, true> $active */
    private function retainTexture(?string $path, array &$active): ?int
    {
        if ($path === null) {
            return null;
        }
        $active[$path] = true;
        if (!isset($this->albedoTextures[$path])) {
            try {
                $image = TextureImage::load($path);
                glActiveTexture(GL_TEXTURE0);
                glGenTextures(1, $texture);
                glBindTexture(GL_TEXTURE_2D, $texture);
                glTexImage2D(GL_TEXTURE_2D, 0, GL_RGBA8, $image->width(), $image->height(), 0, GL_RGBA, GL_UNSIGNED_BYTE, $image->buffer());
                glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, GL_LINEAR);
                glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, GL_LINEAR_MIPMAP_LINEAR);
                glGenerateMipmap(GL_TEXTURE_2D);
                glBindTexture(GL_TEXTURE_2D, 0);
                $this->albedoTextures[$path] = ['texture' => $texture, 'error' => null];
            } catch (RuntimeException $exception) {
                $this->albedoTextures[$path] = ['texture' => null, 'error' => 'Texture ' . basename($path) . ' - ' . $exception->getMessage()];
            }
        }
        $entry = $this->albedoTextures[$path];
        $this->textureError ??= $entry['error'];
        return $entry['texture'];
    }

    /** @return array<string, int> */
    private static function uniforms(int $program, array $names): array
    {
        $locations = [];
        foreach ($names as $name) {
            $locations[$name] = glGetUniformLocation($program, $name);
        }
        return $locations;
    }

    /** @param list<Mat4> $joints */
    private function setSkin(int $program, int $enabledLocation, array $joints): void
    {
        glUniform1i($enabledLocation, (int) ($joints !== []));
        foreach ($joints as $index => $matrix) {
            $location = $this->jointLocations[$program][$index] ??= glGetUniformLocation($program, 'skinJoints[' . $index . ']');
            glUniformMatrix4f($location, false, $matrix);
        }
    }

    private function updateSkyImages(?GlobalLighting $lighting): void
    {
        $paths = array_filter([$lighting?->skyImagePath, $lighting?->skyBlend()[0] ?? null]);
        foreach (array_diff_key($this->skyImages, array_fill_keys($paths, true)) as $path => [$image]) {
            if ($image !== null) {
                glDeleteTextures(1, $image[0]);
            }
            unset($this->skyImages[$path]);
        }
        foreach ($paths as $path) {
            [, $error] = $this->skyImages[$path] ??= $this->loadSkyImage($path);
            $this->textureError ??= $error;
        }
    }

    /** @return array{?array{int, bool}, ?string} */
    private function loadSkyImage(string $path): array
    {
        try {
            $image = TextureImage::loadSky($path);
            $buffer = $image->buffer();
            $hdr = $buffer instanceof FloatBuffer;
            glGenTextures(1, $texture);
            glBindTexture(GL_TEXTURE_2D, $texture);
            glTexImage2D(GL_TEXTURE_2D, 0, $hdr ? GL_RGB32F : GL_SRGB8_ALPHA8, $image->width(), $image->height(), 0,
                $hdr ? GL_RGB : GL_RGBA, $hdr ? GL_FLOAT : GL_UNSIGNED_BYTE, $buffer);
            glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, GL_REPEAT);
            glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_T, GL_CLAMP_TO_EDGE);
            glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, GL_LINEAR);
            glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, GL_LINEAR);
            glBindTexture(GL_TEXTURE_2D, 0);
            return [[$texture, $hdr], null];
        } catch (RuntimeException $exception) {
            return [null, 'Sky image ' . basename($path) . ' - ' . $exception->getMessage()];
        }
    }

    private function drawSky(Mat4 $viewProjection, GlobalLighting $lighting, Vec3 $sunDirection): void
    {
        if ($this->skyProgram === null) {
            $this->initializeSky();
        }

        $uniforms = $this->skyUniforms;
        glUseProgram($this->skyProgram);
        glUniformMatrix4f($uniforms['viewProjection'], false, $viewProjection);
        glUniform3f($uniforms['skyColor'], ...$lighting->skyColor);
        glUniform3f($uniforms['sunDirection'], $sunDirection->x, $sunDirection->y, $sunDirection->z);
        $this->setLightColor($uniforms['sunLight'], $lighting->sunColor, $lighting->sunIntensity);
        glUniform1f($uniforms['exposure'], $lighting->exposure);
        [$path, $weight] = $lighting->skyBlend() ?? [null, 0.0];
        $image = $this->skyImages[$lighting->skyImagePath ?? ''][0] ?? null;
        $target = $this->skyImages[$path ?? ''][0] ?? null;
        glUniform1i($uniforms['skyImageMode'], $image === null ? 0 : ($image[1] ? 2 : 1));
        glUniform1i($uniforms['skyBlendMode'], $target === null ? 0 : ($target[1] ? 2 : 1));
        glUniform1f($uniforms['skyBlendWeight'], $weight);
        glUniform1i($uniforms['skyImage'], 0);
        glUniform1i($uniforms['skyBlendImage'], 2);
        glBindTexture(GL_TEXTURE_2D, $image[0] ?? $this->whiteTexture);
        glActiveTexture(GL_TEXTURE2);
        glBindTexture(GL_TEXTURE_2D, $target[0] ?? $this->whiteTexture);
        glActiveTexture(GL_TEXTURE0);

        // Draw at the far plane where opaque geometry has left the depth buffer clear.
        glDepthFunc(GL_LEQUAL);
        glDepthMask(false);
        $this->drawViewportTriangle();
        glDepthMask(true);
        glDepthFunc(GL_LESS);
    }

    private function initializeSky(): void
    {
        $fragmentSource = "#version 410 core\n" . self::TONE_MAPPING_SHADER . "\n" . <<<'GLSL'
            uniform vec3 skyColor;
            uniform vec3 sunDirection;
            uniform vec3 sunLight;
            uniform float exposure;
            uniform int skyImageMode;
            uniform sampler2D skyImage;
            uniform float skyBlendWeight;
            uniform int skyBlendMode;
            uniform sampler2D skyBlendImage;
            in vec3 nearPoint;
            in vec3 farPoint;
            out vec4 fragmentColor;

            vec3 shadeSky(sampler2D image, int mode, vec3 ray) {
                if (mode != 0) {
                    const float PI = 3.14159265359;
                    float longitude = dot(ray.xz, ray.xz) > 1e-10 ? atan(ray.z, ray.x) : 0.0;
                    vec2 uv = vec2(0.5 + longitude / (2.0 * PI), 0.5 + asin(clamp(ray.y, -1.0, 1.0)) / PI);
                    vec3 radiance = texture(image, uv).rgb * exp2(exposure);
                    if (mode == 2) {
                        return toneMap(min(radiance, vec3(10000.0)));
                    }
                    vec3 srgb = mix(12.92 * radiance, 1.055 * pow(radiance, vec3(1.0 / 2.4)) - 0.055,
                        step(vec3(0.0031308), radiance));
                    return clamp(srgb, 0.0, 1.0);
                }
                vec3 sky = pow(clamp(skyColor, 0.0, 1.0), vec3(2.2));
                float brightness = dot(sky, vec3(0.2126, 0.7152, 0.0722));
                vec3 horizon = mix(sky, vec3(brightness), 0.35) * 1.08;
                vec3 zenith = pow(sky, vec3(1.65)) * 0.43;
                float elevation = 1.0 - exp(-8.0 * max(ray.y, 0.0));
                vec3 atmosphere = mix(horizon, zenith, elevation);
                atmosphere = mix(atmosphere, sky * 0.07, smoothstep(0.0, 0.18, -ray.y));

                float sunAlignment = max(dot(ray, sunDirection), 0.0);
                float halo = 0.16 * pow(sunAlignment, 64.0);
                float disk = smoothstep(cos(radians(0.75)), cos(radians(0.5)), sunAlignment);
                vec3 radiance = atmosphere + sunLight * (halo + 3.0 * disk);
                return toneMap(radiance * exp2(exposure));
            }

            void main() {
                vec3 ray = normalize(farPoint - nearPoint);
                vec3 color = shadeSky(skyImage, skyImageMode, ray);
                if (skyBlendWeight > 0.0) {
                    color = mix(color, shadeSky(skyBlendImage, skyBlendMode, ray), skyBlendWeight);
                }
                fragmentColor = vec4(color, 1.0);
            }
            GLSL;

        $this->skyProgram = $this->createProgram("#version 410 core\n" . self::VIEW_RAY_VERTEX_SHADER, $fragmentSource);
        $this->skyUniforms = self::uniforms($this->skyProgram,
            ['viewProjection', 'skyColor', 'sunDirection', 'sunLight', 'exposure', 'skyImageMode', 'skyImage',
                'skyBlendWeight', 'skyBlendMode', 'skyBlendImage']);
    }

    private function drawGrid(ViewportProjection $view, Scene $scene, ?Vec3 $direction, ?Mat4 $lightMatrix, float $shadowDistance = 0.0): void
    {
        if ($this->gridProgram === null) {
            $this->initializeGrid();
        }

        glUseProgram($this->gridProgram);
        $orthographic = $view->kind !== ViewportKind::Perspective;
        $this->setLighting($this->gridProgram, $orthographic ? null : $scene->lighting, $view->eye, $direction, $lightMatrix, shadowDistance: $shadowDistance);
        glUniformMatrix4f($this->gridViewProjectionLocation, false, $view->matrix);
        glUniform1i($this->gridNormalAxisLocation, $view->kind->gridNormalAxis());
        glUniform1i($this->gridOrthographicLocation, (int) $orthographic);

        // Test against the opaque scene while preserving its depth buffer.
        glDepthMask(false);
        glEnable(GL_BLEND);
        glBlendFunc(GL_SRC_ALPHA, GL_ONE_MINUS_SRC_ALPHA);
        $this->drawViewportTriangle();
        glDisable(GL_BLEND);
        glDepthMask(true);
    }

    private function initializeGrid(): void
    {
        $fragmentSource = "#version 410 core\n" . self::LIGHTING_SHADER . "\n" . <<<'GLSL'
            uniform int normalAxis;
            uniform bool orthographic;
            in vec3 nearPoint;
            in vec3 farPoint;
            out vec4 fragmentColor;

            float gridLine(vec2 coordinate, vec2 pixelSize) {
                vec2 distanceToLine = abs(fract(coordinate + 0.5) - 0.5) / pixelSize;
                vec2 coverage = 1.0 - smoothstep(vec2(0.0), vec2(1.0), distanceToLine);
                vec2 visible = 1.0 - smoothstep(vec2(0.14), vec2(0.42), pixelSize);
                return max(coverage.x * visible.x, coverage.y * visible.y);
            }

            void main() {
                // Intersect the view ray with the world plane for this view.
                vec3 ray = farPoint - nearPoint;
                // Keep the screen-space derivatives finite for rays along the horizon.
                float step = ray[normalAxis];
                float safeStep = (step < 0.0 ? -1.0 : 1.0) * max(abs(step), 0.00001);
                float t = clamp(-nearPoint[normalAxis] / safeStep, 0.0, 1.0);
                vec3 world = nearPoint + t * ray;
                vec2 coordinates = normalAxis == 0 ? world.zy : normalAxis == 1 ? world.xz : world.xy;
                vec2 pixelSize = max(fwidth(coordinates), vec2(0.00001));
                float minor = gridLine(coordinates, pixelSize) * (orthographic ? 1.0 : 1.0 - smoothstep(0.14, 0.35, t));
                float major = gridLine(coordinates / 10.0, pixelSize / 10.0);
                float horizontalAxis = 1.0 - smoothstep(0.35, 1.25, abs(coordinates.y) / pixelSize.y);
                float verticalAxis = 1.0 - smoothstep(0.35, 1.25, abs(coordinates.x) / pixelSize.x);

                vec4 color = vec4(mix(vec3(0.36, 0.39, 0.42), vec3(0.54, 0.56, 0.60), major),
                                  max(minor * 0.55, major * 0.72));
                vec4 red = vec4(0.76, 0.25, 0.25, 0.88);
                vec4 green = vec4(0.38, 0.68, 0.24, 0.88);
                vec4 blue = vec4(0.24, 0.46, 0.82, 0.88);
                color = mix(color, normalAxis == 0 ? blue : red, horizontalAxis);
                color = mix(color, normalAxis == 1 ? blue : green, verticalAxis);
                float fade = orthographic ? 1.0 : 1.0 - smoothstep(0.20, 0.82, t);

                if (lightingEnabled) {
                    vec3 ground = illuminate(vec3(0.16, 0.19, 0.24), world, vec3(0.0, 1.0, 0.0), 0.0);
                    fragmentColor = vec4(mix(ground, color.rgb, color.a), fade);
                } else {
                    fragmentColor = vec4(color.rgb, color.a * fade);
                }
            }
            GLSL;

        $this->gridProgram = $this->createProgram("#version 410 core\n#define GRID_PLANE\n" . self::VIEW_RAY_VERTEX_SHADER, $fragmentSource);
        $this->gridViewProjectionLocation = glGetUniformLocation($this->gridProgram, 'viewProjection');
        $this->gridNormalAxisLocation = glGetUniformLocation($this->gridProgram, 'normalAxis');
        $this->gridOrthographicLocation = glGetUniformLocation($this->gridProgram, 'orthographic');
    }

    private function drawViewportTriangle(): void
    {
        if ($this->viewportVertexArray === null) {
            glGenVertexArrays(1, $vertexArray);
            $this->viewportVertexArray = $vertexArray;
        }
        glBindVertexArray($this->viewportVertexArray);
        glDrawArrays(GL_TRIANGLES, 0, 3);
        ++$this->drawCalls;
        ++$this->triangles;
    }

    private function updateRayShadows(Scene $scene, ?ViewportProjection $view, array $positions, array $colors): void
    {
        $this->rayShadowSettings = RayShadowScene::OFF;
        $meshes = $instances = $empty = null;
        $version = $this->rayMeshVersion;
        if ($this->rayTextures === null) {
            glGenTextures(2, $meshTexture, $instanceTexture);
            glGenBuffers(2, $meshBuffer, $instanceBuffer);
            $this->rayTextures = [$meshTexture, $instanceTexture];
            $this->rayBuffers = [$meshBuffer, $instanceBuffer];
            $empty = new FloatBuffer([0.0, 0.0, 0.0, 0.0]);
        }
        if ($view !== null && RayShadowScene::enabled($scene->lighting) && $positions !== []) {
            if ($this->rayShadows === null) {
                $limit = 0;
                glGetInteger64v(GL_MAX_TEXTURE_BUFFER_SIZE, $limit);
                $this->rayShadows = new RayShadowScene(min($limit, RayShadowScene::MAX_TEXELS));
            }
            [$this->rayShadowSettings, $meshes, $instances, $version] = $this->rayShadows->update($scene, $view->eye, $positions, $colors);
        }
        foreach ([$meshes, $instances] as $index => $data) {
            glActiveTexture(GL_TEXTURE0 + self::RAY_MESH_UNIT + $index);
            glBindTexture(GL_TEXTURE_BUFFER, $this->rayTextures[$index]);
            $changed = $index === 0 ? $this->rayMeshVersion !== $version : $this->rayInstances !== $instances;
            if ($empty !== null || ($data !== null && $changed)) {
                glBindBuffer(GL_TEXTURE_BUFFER, $this->rayBuffers[$index]);
                glBufferData(GL_TEXTURE_BUFFER, $data ?? $empty, $index === 0 ? GL_STATIC_DRAW : GL_DYNAMIC_DRAW);
                glTexBuffer(GL_TEXTURE_BUFFER, GL_RGBA32F, $this->rayBuffers[$index]);
            }
        }
        glBindBuffer(GL_TEXTURE_BUFFER, 0);
        glActiveTexture(GL_TEXTURE0);
        if ($instances !== null) {
            $this->rayMeshVersion = $version;
            $this->rayInstances = $instances;
        }
    }

    /** @param array{int, FloatBuffer, FloatBuffer, FloatBuffer}|null $lights */
    private function setLighting(
        int $program,
        ?GlobalLighting $lighting,
        Vec3 $eye,
        ?Vec3 $direction,
        ?Mat4 $lightMatrix,
        ?array $lights = null,
        float $shadowDistance = 0.0,
        bool $withSdfgi = false,
        bool $withRayShadows = false,
    ): void
    {
        if (!isset($this->lightingUniforms[$program])) {
            foreach (self::LIGHT_UNIFORMS as $uniform) {
                $this->lightingUniforms[$program][$uniform] = glGetUniformLocation($program, $uniform);
            }
        }
        $uniforms = $this->lightingUniforms[$program];
        $environment = $lighting !== null && $lighting->enabled;
        $enabled = $environment || $lights !== null;
        glUniform1i($uniforms['lightingEnabled'], (int) $enabled);
        glUniform1i($uniforms['shadowMap'], 1);
        glUniform1i($uniforms['sceneLightCount'], $lights[0] ?? 0);
        glUniform1i($uniforms['rayMeshes'], self::RAY_MESH_UNIT);
        glUniform1i($uniforms['rayInstances'], self::RAY_MESH_UNIT + 1);
        glUniform4f($uniforms['rayShadow'], ...($withRayShadows ? $this->rayShadowSettings : RayShadowScene::OFF));
        [$blockerCount, $blockerRows, $blockerMasks] = $this->lightBlockers;
        glUniform1i($uniforms['lightBlockerCount'], $lights === null ? 0 : $blockerCount);
        if ($lights !== null && $blockerCount > 0) {
            glUniform4fv($uniforms['lightBlockerRows[0]'], $blockerRows);
            glUniform1fv($uniforms['lightBlockerMasks[0]'], $blockerMasks);
        }
        if ($withSdfgi && $environment && $this->sdfgi !== null) {
            $this->sdfgi->setUniforms($uniforms, $lighting->sdfgiStrength);
        } else {
            glUniform1f($uniforms['sdfgiStrength'], 0.0);
        }
        if (!$enabled) {
            return;
        }
        if ($lights !== null) {
            [, $positions, $directions, $colors] = $lights;
            glUniform4fv($uniforms['sceneLightPositions[0]'], $positions);
            glUniform4fv($uniforms['sceneLightDirections[0]'], $directions);
            glUniform4fv($uniforms['sceneLightColors[0]'], $colors);
        }

        [$volume, $brightness] = $lighting?->lightingVolume() ?? [null, 1.0];
        if ($volume === null) {
            glUniform4f($uniforms['lightingVolumeMin'], 0.0, 0.0, 0.0, 0.0);
        } else {
            $min = $volume->minimum;
            $max = $volume->maximum;
            glUniform4f($uniforms['lightingVolumeMin'], $min->x, $min->y, $min->z, 1.0);
            glUniform4f($uniforms['lightingVolumeMax'], $max->x, $max->y, $max->z, $brightness);
        }
        glUniform3f($uniforms['eyePosition'], $eye->x, $eye->y, $eye->z);
        glUniform1i($uniforms['shadowEnabled'], (int) ($lightMatrix !== null));
        if (!$environment) {
            glUniform3f($uniforms['sunDirection'], 0.0, 1.0, 0.0);
            glUniform3f($uniforms['sunLight'], 0.0, 0.0, 0.0);
            glUniform3f($uniforms['skyLight'], 0.0, 0.0, 0.0);
            glUniform3f($uniforms['groundLight'], 0.0, 0.0, 0.0);
            glUniform1f($uniforms['specular'], 0.5);
            glUniform1f($uniforms['exposure'], 0.0);
            return;
        }
        glUniform3f($uniforms['sunDirection'], $direction->x, $direction->y, $direction->z);
        $this->setLightColor($uniforms['sunLight'], $lighting->sunColor, $lighting->sunIntensity);
        $this->setLightColor($uniforms['skyLight'], $lighting->skyColor, $lighting->ambientIntensity);
        $this->setLightColor($uniforms['groundLight'], $lighting->groundColor, $lighting->ambientIntensity);
        glUniform1f($uniforms['specular'], $lighting->specular);
        glUniform1f($uniforms['exposure'], $lighting->exposure);

        if ($lightMatrix !== null) {
            glUniformMatrix4f($uniforms['lightViewProjection'], false, $lightMatrix);
            glUniform1f($uniforms['shadowStrength'], $lighting->shadowStrength);
            glUniform1f($uniforms['shadowSoftness'], $lighting->shadowSoftness);
            glUniform1f($uniforms['shadowDistance'], $shadowDistance);
        }
    }

    /** @param array{float, float, float} $color */
    private function setLightColor(int $location, array $color, float $strength): void
    {
        glUniform3f($location, $color[0] * $strength, $color[1] * $strength, $color[2] * $strength);
    }

    /** @param array<array{Mat4, array{int, int, list<Vec4>, int, ?int}, ?Material3D, int, list<Mat4>, ?MeshInstance3D, ?Vec3, ?int, Mesh, Entity}> $draws */
    private function drawShadows(array $draws, Vec3 $direction, ?Vec3 $eye, float $distance): Mat4
    {
        $local = $eye !== null && $distance > 0.0;
        $sun = [$direction->x, $direction->y, $direction->z];
        $stamp = $local ? null : [];
        if ($stamp !== null) {
            foreach ($draws as [, , , , $joints, , , , , $entity]) {
                if ($joints !== []) {
                    $stamp = null;
                    break;
                }
                $stamp[] = [$entity, $entity->transformRevision()];
            }
        }
        if ($stamp !== null && $this->staticShadowMap !== null
            && $this->staticShadowMap[0] === $sun && $this->staticShadowMap[1] === $stamp) {
            return $this->staticShadowMap[2];
        }

        if ($this->shadowFramebuffer === null) {
            $this->initializeShadows();
        }

        $bounds = array_map(static fn (array $draw): array => [$draw[0], $draw[1][2], $draw[4]], $draws);
        $lightMatrix = SunShadowProjection::make($direction, $bounds, $eye, $distance, self::SHADOW_SIZE);

        glBindFramebuffer(GL_FRAMEBUFFER, $this->shadowFramebuffer);
        glViewport(0, 0, self::SHADOW_SIZE, self::SHADOW_SIZE);
        glClear(GL_DEPTH_BUFFER_BIT);
        glUseProgram($this->shadowProgram);
        glEnable(GL_POLYGON_OFFSET_FILL);
        glPolygonOffset(1.5, 2.0);
        $enabledLocation = $this->surfaceUniforms[$this->shadowProgram]['skinEnabled'] ??=
            glGetUniformLocation($this->shadowProgram, 'skinEnabled');
        foreach ($draws as [$model, [$vertexArray, $vertexCount, $corners], , , $joints]) {
            $transform = $lightMatrix * $model;
            if ($local && !Frustum::intersects($transform, $corners, $joints)) {
                continue;
            }
            glBindVertexArray($vertexArray);
            $this->setSkin($this->shadowProgram, $enabledLocation, $joints);
            glUniformMatrix4f($this->shadowTransformLocation, false, $transform);
            glDrawArrays(GL_TRIANGLES, 0, $vertexCount);
            ++$this->drawCalls;
            $this->triangles += intdiv($vertexCount, 3);
        }
        glDisable(GL_POLYGON_OFFSET_FILL);
        glBindFramebuffer(GL_FRAMEBUFFER, 0);

        $this->staticShadowMap = $stamp === null ? null : [$sun, $stamp, $lightMatrix];
        return $lightMatrix;
    }

    private function initializeShadowTexture(): void
    {
        // Keep the sampler complete before a scene needs a full-size shadow map.
        glGenTextures(1, $texture);
        glBindTexture(GL_TEXTURE_2D, $texture);
        glTexImage2D(GL_TEXTURE_2D, 0, GL_DEPTH_COMPONENT24, 1, 1, 0, GL_DEPTH_COMPONENT, GL_UNSIGNED_INT, null);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, GL_LINEAR);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, GL_LINEAR);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, GL_CLAMP_TO_EDGE);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_T, GL_CLAMP_TO_EDGE);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_COMPARE_MODE, GL_COMPARE_REF_TO_TEXTURE);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_COMPARE_FUNC, GL_LEQUAL);
        glBindTexture(GL_TEXTURE_2D, 0);
        $this->shadowTexture = $texture;
    }

    private function initializeShadows(): void
    {
        $this->shadowProgram = $this->createProgram(
            "#version 410 core\n" . self::SKINNING . "\nlayout(location = 0) in vec3 position;\nuniform mat4 transform;\n"
                . 'void main() { gl_Position = transform * vertexPosition(position); }',
            "#version 410 core\nvoid main() {}",
        );
        $this->shadowTransformLocation = glGetUniformLocation($this->shadowProgram, 'transform');

        glBindTexture(GL_TEXTURE_2D, $this->shadowTexture);
        glTexImage2D(GL_TEXTURE_2D, 0, GL_DEPTH_COMPONENT24, self::SHADOW_SIZE, self::SHADOW_SIZE, 0,
            GL_DEPTH_COMPONENT, GL_UNSIGNED_INT, null);

        glGenFramebuffers(1, $framebuffer);
        glBindFramebuffer(GL_FRAMEBUFFER, $framebuffer);
        glFramebufferTexture2D(GL_FRAMEBUFFER, GL_DEPTH_ATTACHMENT, GL_TEXTURE_2D, $this->shadowTexture, 0);
        glDrawBuffer(GL_NONE);
        glReadBuffer(GL_NONE);
        $status = glCheckFramebufferStatus(GL_FRAMEBUFFER);
        glBindFramebuffer(GL_FRAMEBUFFER, 0);
        glBindTexture(GL_TEXTURE_2D, 0);
        if ($status !== GL_FRAMEBUFFER_COMPLETE) {
            throw new RuntimeException('Shadow framebuffer is incomplete.');
        }
        $this->shadowFramebuffer = $framebuffer;
    }

    public static function createProgram(string $vertexSource, string $fragmentSource): int
    {
        $program = glCreateProgram();
        try {
            $status = 0;
            foreach ([GL_VERTEX_SHADER => $vertexSource, GL_FRAGMENT_SHADER => $fragmentSource] as $type => $source) {
                $shader = glCreateShader($type);
                try {
                    glShaderSource($shader, $source);
                    glCompileShader($shader);
                    glGetShaderiv($shader, GL_COMPILE_STATUS, $status);
                    if (!$status) {
                        throw new RuntimeException('Shader compilation failed - ' . glGetShaderInfoLog($shader, 4096));
                    }
                    glAttachShader($program, $shader);
                } finally {
                    glDeleteShader($shader);
                }
            }
            glLinkProgram($program);
            glGetProgramiv($program, GL_LINK_STATUS, $status);
            if (!$status) {
                throw new RuntimeException('Shader program linking failed - ' . glGetProgramInfoLog($program, 4096));
            }
        } catch (\Throwable $exception) {
            glDeleteProgram($program);
            throw $exception;
        }

        return $program;
    }

    /** @param array<int, true> $activeMeshes Object IDs of the meshes in the current scene. */
    private function releaseUnusedGeometry(array $activeMeshes): void
    {
        $unused = [];
        foreach ($this->geometry as $mesh) {
            if (!isset($activeMeshes[spl_object_id($mesh)])) {
                $unused[] = $mesh;
            }
        }
        foreach ($unused as $mesh) {
            [$vertexArray, , , $vertexBuffer, $uvBuffer] = $this->geometry[$mesh];
            glDeleteVertexArrays(1, $vertexArray);
            glDeleteBuffers(1, $vertexBuffer);
            if ($uvBuffer !== null) {
                glDeleteBuffers(1, $uvBuffer);
            }
            unset($this->geometry[$mesh]);
        }
    }

    /** @return array{int, int, list<Vec4>, int, ?int} Vertex array, vertex count, bounds corners, vertex buffer, and UV buffer. */
    private function retainGeometry(Mesh $mesh, ?Skin3D $skin, array &$active): array
    {
        $resource = $skin ?? $mesh;
        $active[spl_object_id($resource)] = true;
        return $this->geometry[$resource] ??= $this->upload($mesh, $skin);
    }

    /** @return array{int, int, list<Vec4>, int, ?int} Vertex array, vertex count, bounds corners, vertex buffer, and UV buffer. */
    private function upload(Mesh $mesh, ?Skin3D $skin): array
    {
        $stride = (Mesh::COMPONENTS_PER_VERTEX + ($skin === null ? 0 : 8)) * 4;
        glGenVertexArrays(1, $vertexArray);
        glBindVertexArray($vertexArray);
        glGenBuffers(1, $vertexBuffer);
        glBindBuffer(GL_ARRAY_BUFFER, $vertexBuffer);
        glBufferData(GL_ARRAY_BUFFER, new FloatBuffer($skin?->vertexData() ?? $mesh->vertices), GL_STATIC_DRAW);

        glVertexAttribPointer(0, 3, GL_FLOAT, false, $stride, 0);
        glEnableVertexAttribArray(0);
        glVertexAttribPointer(1, 3, GL_FLOAT, false, $stride, 3 * 4);
        glEnableVertexAttribArray(1);
        if ($skin !== null) {
            glVertexAttribPointer(2, 4, GL_FLOAT, false, $stride, 6 * 4);
            glEnableVertexAttribArray(2);
            glVertexAttribPointer(3, 4, GL_FLOAT, false, $stride, 10 * 4);
            glEnableVertexAttribArray(3);
        }

        $uvBuffer = null;
        if ($mesh->texcoords !== null) {
            glGenBuffers(1, $uvBuffer);
            glBindBuffer(GL_ARRAY_BUFFER, $uvBuffer);
            glBufferData(GL_ARRAY_BUFFER, new FloatBuffer($mesh->texcoords), GL_STATIC_DRAW);
            glVertexAttribPointer(4, 2, GL_FLOAT, false, 0, 0);
            glEnableVertexAttribArray(4);
        }

        return [
            $vertexArray,
            intdiv(count($mesh->vertices), Mesh::COMPONENTS_PER_VERTEX),
            iterator_to_array($mesh->boundsCorners(), false),
            $vertexBuffer,
            $uvBuffer,
        ];
    }
}
