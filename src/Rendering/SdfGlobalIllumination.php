<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\RigidBody3D;
use GameEngine\Scene\Scene;
use GameEngine\Scene\SkinnedMesh3D;
use GL\Math\Vec3;

/** @internal Caches a camera-local field and provides its textures to the lighting shaders. */
final class SdfGlobalIllumination
{
    private const UPDATE_INTERVAL = 0.3;
    private const FIELD_UNIT = 4;
    private const SURFACE_UNIT = 5;

    public const SHADER = "\n#define SDF_SIZE " . SignedDistanceField::SIZE . "\n" . <<<'GLSL'
        uniform sampler2D sdfField;
        uniform sampler2D sdfSurface;
        uniform vec4 sdfOriginCell;
        uniform float sdfgiStrength;

        bool sdfContains(vec3 point) {
            return all(greaterThanEqual(point, vec3(0.0))) && all(lessThan(point, vec3(float(SDF_SIZE))));
        }

        float sdfSlice(vec2 xy, float z) {
            vec2 atlas = (vec2(xy.x, xy.y + z * float(SDF_SIZE)) + 0.5) / vec2(SDF_SIZE, SDF_SIZE * SDF_SIZE);
            return textureLod(sdfField, atlas, 0.0).a;
        }

        float sdfDistance(vec3 point) {
            vec3 centered = clamp(point - 0.5, vec3(0.0), vec3(float(SDF_SIZE - 1)));
            float slice = floor(centered.z);
            return mix(sdfSlice(centered.xy, slice), sdfSlice(centered.xy, min(slice + 1.0, float(SDF_SIZE - 1))), fract(centered.z));
        }

        bool sdfTrace(vec3 start, vec3 ray, out vec3 hit, out float travelled) {
            travelled = 0.45;
            for (int step = 0; step < 20; ++step) {
                hit = start + ray * travelled;
                if (!sdfContains(hit) || travelled > float(SDF_SIZE) * 0.5) break;
                float distance = sdfDistance(hit);
                if (distance < 0.18) return true;
                // Interpolation can overestimate distance near a voxel edge.
                travelled += max(0.22, distance * 0.72);
            }
            return false;
        }

        vec3 evaluateSdfgi(vec3 world, vec3 normal) {
            if (sdfgiStrength <= 0.0) return vec3(0.0);
            vec3 point = (world - sdfOriginCell.xyz) / sdfOriginCell.w;
            if (!sdfContains(point)) return vec3(0.0);
            vec3 margin = min(point, vec3(float(SDF_SIZE)) - point);
            float fade = smoothstep(1.0, 5.0, min(margin.x, min(margin.y, margin.z)));
            if (fade <= 0.0) return vec3(0.0);

            vec3 axis = abs(normal.y) < 0.9 ? vec3(0.0, 1.0, 0.0) : vec3(1.0, 0.0, 0.0);
            vec3 tangent = normalize(cross(axis, normal));
            vec3 bitangent = cross(normal, tangent);
            vec3 start = point + normal * 1.05;
            vec3 bounce = vec3(0.0);
            for (int i = 0; i < 4; ++i) {
                float angle = (float(i) + 0.5) * 1.5707963;
                vec3 ray = normalize(normal * 0.66 + tangent * cos(angle) + bitangent * sin(angle));
                vec3 hit;
                float travelled;
                if (!sdfTrace(start, ray, hit, travelled)) continue;
                ivec3 cell = ivec3(hit);
                ivec2 texel = ivec2(cell.x, cell.y + cell.z * SDF_SIZE);
                vec4 surface = texelFetch(sdfSurface, texel, 0);
                vec3 albedo = texelFetch(sdfField, texel, 0).rgb;
                vec3 facing = dot(surface.xyz, ray) > 0.0 ? -surface.xyz : surface.xyz;
                vec3 sampleWorld = sdfOriginCell.xyz + hit * sdfOriginCell.w;
                float lambert = max(0.0, dot(facing, sunDirection));
                bool indoors = insideLightingVolume(sampleWorld);
                vec3 incoming = albedo * (mix(groundLight, skyLight, facing.y * 0.5 + 0.5) * 0.4
                    + sunLight * lambert * sunlightVisibility(sampleWorld, lambert) + surface.w)
                    + shadeSceneLights(sampleWorld, facing, -ray, albedo, vec3(0.0), 1.0, indoors);
                float distance = travelled * sdfOriginCell.w;
                bounce += incoming * (indoors ? lightingVolumeMax.w : 1.0)
                    / (1.0 + distance * distance * 0.16);
            }
            return bounce * (0.25 * sdfgiStrength * fade);
        }
        GLSL;

    private ?Scene $scene = null;
    private ?Vec3 $center = null;
    private ?Bounds3D $bounds = null;
    private float $range = 0.0;
    private float $checkedAt = -INF;
    private array $stamp = [];
    private bool $available = false;
    /** @var array{int, int}|null */
    private ?array $textures = null;

    public function update(Scene $scene, Vec3 $eye, float $range): void
    {
        $range = max(4.0, min(40.0, $range));
        $now = hrtime(true) / 1e9;
        $sceneChanged = $this->scene !== $scene;
        if (!$sceneChanged && $now - $this->checkedAt < self::UPDATE_INTERVAL) {
            return;
        }
        $this->checkedAt = $now;
        $cellSize = $range * 2.0 / SignedDistanceField::SIZE;
        $moveVolume = $sceneChanged || $this->range !== $range || $this->center === null
            || Vec3::distance($eye, $this->center) > $range * 0.38;
        if ($moveVolume) {
            $center = new Vec3(round($eye->x / $cellSize), round($eye->y / $cellSize), round($eye->z / $cellSize)) * $cellSize;
            $extent = new Vec3($range, $range, $range);
            $this->bounds = new Bounds3D($center - $extent, $center + $extent);
            $this->center = $center;
            $this->range = $range;
            $this->scene = $scene;
        }

        $solids = $stamp = [];
        foreach ($scene->entities() as $node) {
            if ($node->mesh === null || $node instanceof SkinnedMesh3D || $node instanceof RigidBody3D
                || $node->isInGroup('no_sdfgi') || !Bounds3D::forNode($node)->intersects($this->bounds)) {
                continue;
            }
            $solids[] = $node;
            $stamp[] = [$node, $node->transformRevision(), $node->material];
        }
        if (!$moveVolume && $stamp === $this->stamp) {
            return;
        }
        $this->stamp = $stamp;
        $field = SignedDistanceField::build($solids, $this->bounds, $cellSize);
        $this->available = $field !== null;
        if ($field === null) {
            return;
        }
        if ($this->textures === null) {
            glGenTextures(2, $distance, $surface);
            $this->textures = [$distance, $surface];
        }
        glActiveTexture(GL_TEXTURE0);
        foreach ([$field->distanceAndAlbedo, $field->normalAndEmission] as $index => $data) {
            glBindTexture(GL_TEXTURE_2D, $this->textures[$index]);
            glTexImage2D(GL_TEXTURE_2D, 0, GL_RGBA16F, SignedDistanceField::SIZE, SignedDistanceField::SIZE ** 2,
                0, GL_RGBA, GL_FLOAT, $data);
            glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, $index === 0 ? GL_LINEAR : GL_NEAREST);
            glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, $index === 0 ? GL_LINEAR : GL_NEAREST);
            glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, GL_CLAMP_TO_EDGE);
            glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_T, GL_CLAMP_TO_EDGE);
        }
        glBindTexture(GL_TEXTURE_2D, 0);
    }

    public function clear(): void
    {
        $this->scene = null;
        $this->stamp = [];
        $this->available = false;
    }

    public function bind(): void
    {
        if (!$this->available) {
            return;
        }
        glActiveTexture(GL_TEXTURE0 + self::FIELD_UNIT);
        glBindTexture(GL_TEXTURE_2D, $this->textures[0]);
        glActiveTexture(GL_TEXTURE0 + self::SURFACE_UNIT);
        glBindTexture(GL_TEXTURE_2D, $this->textures[1]);
        glActiveTexture(GL_TEXTURE0);
    }

    public function setUniforms(array $uniforms, float $strength): void
    {
        glUniform1i($uniforms['sdfField'], self::FIELD_UNIT);
        glUniform1i($uniforms['sdfSurface'], self::SURFACE_UNIT);
        glUniform1f($uniforms['sdfgiStrength'], $this->available ? min(1.0, $strength) : 0.0);
        if ($this->available) {
            $origin = $this->bounds->minimum;
            glUniform4f($uniforms['sdfOriginCell'], $origin->x, $origin->y, $origin->z, $this->range * 2.0 / SignedDistanceField::SIZE);
        }
    }
}
