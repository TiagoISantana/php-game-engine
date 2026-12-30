<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use Closure;
use GameEngine\Scene\Scene;
use GL\Math\Vec3;
use RuntimeException;

/** @internal Builds the camera-local field in slices and caches diffuse lighting in a probe atlas. */
final class SdfGlobalIllumination
{
    private const PROBE_SIZE = SdfProbeCache::PROBE_SIZE;
    private const FIELD_UNIT = 4;
    private const SURFACE_UNIT = 5;
    private const PROBE_UNIT = 6;

    public const SHADER = "\n#define SDF_SIZE " . SignedDistanceField::SIZE . "\n#define SDF_PROBES " . self::PROBE_SIZE . "\n" . <<<'GLSL'
        uniform sampler2D sdfIrradiance;
        uniform vec4 sdfOriginCell;
        uniform float sdfgiStrength;

        bool sdfContains(vec3 point) {
            return all(greaterThanEqual(point, vec3(0.0))) && all(lessThan(point, vec3(float(SDF_SIZE))));
        }

        vec3 sampleProbeSlice(vec2 xy, float z, int face) {
            vec2 atlas = vec2(xy.x, xy.y + (z + float(face * SDF_PROBES)) * float(SDF_PROBES)) + 0.5;
            return textureLod(sdfIrradiance, atlas / vec2(SDF_PROBES, 6 * SDF_PROBES * SDF_PROBES), 0.0).rgb;
        }

        vec3 sampleProbes(vec3 point, int face) {
            float z = floor(point.z);
            return mix(sampleProbeSlice(point.xy, z, face),
                sampleProbeSlice(point.xy, min(z + 1.0, float(SDF_PROBES - 1)), face), fract(point.z));
        }

        vec3 evaluateSdfgi(vec3 world, vec3 normal) {
            if (sdfgiStrength <= 0.0) return vec3(0.0);
            vec3 point = (world - sdfOriginCell.xyz) / sdfOriginCell.w;
            if (!sdfContains(point)) return vec3(0.0);
            vec3 margin = min(point, vec3(float(SDF_SIZE)) - point);
            float fade = smoothstep(1.0, 5.0, min(margin.x, min(margin.y, margin.z)));
            if (fade <= 0.0) return vec3(0.0);

            // Bias the probe lookup away from the surface to reduce bleeding through walls.
            vec3 probes = clamp((point + normal * 0.8) * (float(SDF_PROBES) / float(SDF_SIZE)) - 0.5,
                vec3(0.0), vec3(float(SDF_PROBES - 1)));
            vec3 weights = abs(normal);
            vec3 bounce = vec3(0.0);
            if (weights.x > 0.001) bounce += weights.x * sampleProbes(probes, normal.x < 0.0 ? 1 : 0);
            if (weights.y > 0.001) bounce += weights.y * sampleProbes(probes, normal.y < 0.0 ? 3 : 2);
            if (weights.z > 0.001) bounce += weights.z * sampleProbes(probes, normal.z < 0.0 ? 5 : 4);
            return bounce * (sdfgiStrength * fade / max(dot(weights, vec3(1.0)), 0.001));
        }
        GLSL;

    private const BAKE_VERTEX = <<<'GLSL'
        #version 410 core
        const vec2 corners[3] = vec2[3](vec2(-1, -1), vec2(3, -1), vec2(-1, 3));
        void main() { gl_Position = vec4(corners[gl_VertexID], 0.0, 1.0); }
        GLSL;

    private const BAKE_FRAGMENT = <<<'GLSL'
        uniform sampler2D sdfField;
        uniform sampler2D sdfSurface;
        out vec4 irradiance;
        const vec3 axes[6] = vec3[6](
            vec3(1, 0, 0), vec3(-1, 0, 0), vec3(0, 1, 0), vec3(0, -1, 0), vec3(0, 0, 1), vec3(0, 0, -1)
        );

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
                travelled += max(0.22, distance * 0.72);
            }
            return false;
        }

        void main() {
            ivec2 texel = ivec2(gl_FragCoord.xy);
            int layer = texel.y / SDF_PROBES;
            vec3 cell = vec3(texel.x, texel.y % SDF_PROBES, layer % SDF_PROBES);
            vec3 normal = axes[layer / SDF_PROBES];
            vec3 axis = abs(normal.y) < 0.9 ? vec3(0, 1, 0) : vec3(1, 0, 0);
            vec3 tangent = normalize(cross(axis, normal));
            vec3 bitangent = cross(normal, tangent);
            vec3 start = (cell + 0.5) * (float(SDF_SIZE) / float(SDF_PROBES)) + normal * 0.65;
            vec3 bounce = vec3(0.0);
            for (int i = 0; i < 4; ++i) {
                float angle = (float(i) + 0.5) * 1.5707963;
                vec3 ray = normalize(normal * 0.66 + tangent * cos(angle) + bitangent * sin(angle));
                vec3 hit;
                float travelled;
                if (!sdfTrace(start, ray, hit, travelled)) continue;
                ivec3 voxel = ivec3(hit);
                ivec2 sampleTexel = ivec2(voxel.x, voxel.y + voxel.z * SDF_SIZE);
                vec4 surface = texelFetch(sdfSurface, sampleTexel, 0);
                vec3 albedo = texelFetch(sdfField, sampleTexel, 0).rgb;
                vec3 facing = dot(surface.xyz, ray) > 0.0 ? -surface.xyz : surface.xyz;
                vec3 sampleWorld = sdfOriginCell.xyz + hit * sdfOriginCell.w;
                float lambert = max(0.0, dot(facing, sunDirection));
                bool indoors = insideLightingVolume(sampleWorld);
                vec3 incoming = albedo * (mix(groundLight, skyLight, facing.y * 0.5 + 0.5) * 0.4
                    + sunLight * lambert * sunlightVisibility(sampleWorld, lambert, false) + surface.w)
                    + shadeSceneLights(sampleWorld, facing, -ray, albedo, vec3(0.0), 1.0, indoors);
                float distance = travelled * sdfOriginCell.w;
                bounce += incoming * (indoors ? lightingVolumeMax.w : 1.0)
                    / (1.0 + distance * distance * 0.16);
            }
            irradiance = vec4(bounce * 0.25, 1.0);
        }
        GLSL;

    private readonly SdfProbeCache $cache;
    /** @var array{int, int}|null */
    private ?array $textures = null;

    private ?int $bakeProgram = null;
    private int $probeAtlas;
    private int $pendingAtlas;
    private int $probeFramebuffer;
    private int $probeVertexArray;
    private int $originUniform;

    public function __construct()
    {
        $this->cache = new SdfProbeCache();
    }

    public function update(Scene $scene, Vec3 $eye, float $range): void
    {
        $field = $this->cache->update($scene, $eye, $range);
        if ($field !== null) {
            $this->uploadField($field);
        }
    }

    private function uploadField(SignedDistanceField $field): void
    {
        $allocate = $this->textures === null;
        if ($allocate) {
            glGenTextures(2, $distance, $surface);
            $this->textures = [$distance, $surface];
        }
        glActiveTexture(GL_TEXTURE0);
        $size = SignedDistanceField::SIZE;
        foreach ([$field->distanceAndAlbedo, $field->normalAndEmission] as $index => $data) {
            glBindTexture(GL_TEXTURE_2D, $this->textures[$index]);
            glTexImage2D(GL_TEXTURE_2D, 0, GL_RGBA16F, $size, $size ** 2, 0, GL_RGBA, GL_FLOAT, $data);
            if ($allocate) {
                self::textureParameters($index === 0 ? GL_LINEAR : GL_NEAREST);
            }
        }
        glBindTexture(GL_TEXTURE_2D, 0);
    }

    /** @param Closure(int): void $configureLighting */
    public function bake(string $lightingShader, array $stamp, Closure $configureLighting): bool
    {
        $face = $this->cache->nextFace($stamp);
        if ($face === null) {
            return false;
        }
        if ($this->bakeProgram === null) {
            $this->initializeProbes($lightingShader);
        }

        glBindFramebuffer(GL_FRAMEBUFFER, $this->probeFramebuffer);
        glFramebufferTexture2D(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_TEXTURE_2D, $this->pendingAtlas, 0);
        glViewport(0, $face * self::PROBE_SIZE ** 2, self::PROBE_SIZE, self::PROBE_SIZE ** 2);
        glDisable(GL_DEPTH_TEST);
        glUseProgram($this->bakeProgram);
        $configureLighting($this->bakeProgram);
        glUniform4f($this->originUniform, ...$this->cache->origin());
        glActiveTexture(GL_TEXTURE0 + self::FIELD_UNIT);
        glBindTexture(GL_TEXTURE_2D, $this->textures[0]);
        glActiveTexture(GL_TEXTURE0 + self::SURFACE_UNIT);
        glBindTexture(GL_TEXTURE_2D, $this->textures[1]);
        glActiveTexture(GL_TEXTURE0);
        glBindVertexArray($this->probeVertexArray);
        glDrawArrays(GL_TRIANGLES, 0, 3);
        glBindFramebuffer(GL_FRAMEBUFFER, 0);
        glEnable(GL_DEPTH_TEST);

        if ($this->cache->finishFace()) {
            [$this->probeAtlas, $this->pendingAtlas] = [$this->pendingAtlas, $this->probeAtlas];
        }
        return true;
    }

    private function initializeProbes(string $lightingShader): void
    {
        $this->bakeProgram = Renderer::createProgram(self::BAKE_VERTEX, "#version 410 core\n" . $lightingShader . "\n" . self::BAKE_FRAGMENT);
        glUseProgram($this->bakeProgram);
        glUniform1i(glGetUniformLocation($this->bakeProgram, 'sdfField'), self::FIELD_UNIT);
        glUniform1i(glGetUniformLocation($this->bakeProgram, 'sdfSurface'), self::SURFACE_UNIT);
        $this->originUniform = glGetUniformLocation($this->bakeProgram, 'sdfOriginCell');
        glGenTextures(2, $atlas, $pending);
        glGenFramebuffers(1, $framebuffer);
        glGenVertexArrays(1, $vao);
        [$this->probeAtlas, $this->pendingAtlas, $this->probeFramebuffer, $this->probeVertexArray] = [$atlas, $pending, $framebuffer, $vao];
        glActiveTexture(GL_TEXTURE0);
        foreach ([$atlas, $pending] as $texture) {
            glBindTexture(GL_TEXTURE_2D, $texture);
            glTexImage2D(GL_TEXTURE_2D, 0, GL_RGBA16F, self::PROBE_SIZE, SdfProbeCache::FACES * self::PROBE_SIZE ** 2, 0, GL_RGBA, GL_FLOAT, null);
            self::textureParameters(GL_LINEAR);
        }
        glBindTexture(GL_TEXTURE_2D, 0);
        glBindFramebuffer(GL_FRAMEBUFFER, $framebuffer);
        glFramebufferTexture2D(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_TEXTURE_2D, $atlas, 0);
        $status = glCheckFramebufferStatus(GL_FRAMEBUFFER);
        glBindFramebuffer(GL_FRAMEBUFFER, 0);
        if ($status !== GL_FRAMEBUFFER_COMPLETE) {
            throw new RuntimeException('SDFGI probe framebuffer is incomplete.');
        }
    }

    private static function textureParameters(int $filter): void
    {
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, $filter);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, $filter);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, GL_CLAMP_TO_EDGE);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_T, GL_CLAMP_TO_EDGE);
    }

    public function clear(): void
    {
        $this->cache->clear();
    }

    public function bind(): void
    {
        if ($this->cache->bakedOrigin() !== null) {
            glActiveTexture(GL_TEXTURE0 + self::PROBE_UNIT);
            glBindTexture(GL_TEXTURE_2D, $this->probeAtlas);
            glActiveTexture(GL_TEXTURE0);
        }
    }

    public function setUniforms(array $uniforms, float $strength): void
    {
        $origin = $this->cache->bakedOrigin();
        glUniform1i($uniforms['sdfIrradiance'], $origin !== null ? self::PROBE_UNIT : 0);
        glUniform1f($uniforms['sdfgiStrength'], $origin !== null ? min(1.0, $strength) : 0.0);
        if ($origin !== null) {
            glUniform4f($uniforms['sdfOriginCell'], ...$origin);
        }
    }
}
