<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\GPUParticles3D;
use GameEngine\Scene\ParticleStyle;

/** @internal Evaluates particle positions and lifetimes on the GPU. */
final class ParticlePass
{
    private const VERTEX = <<<'GLSL'
        #version 410 core
        uniform mat4 viewProjection;
        uniform mat4 model;
        uniform vec4 emitter;
        uniform vec4 lightingVolumeMin;
        uniform vec4 lightingVolumeMax;
        uniform float time;
        uniform float seed;
        uniform int profile;
        uniform float viewportHeight;
        out float life;
        out float brightness;
        out float variation;
        float randomValue(float id) { return fract(sin(id * 12.9898 + seed) * 43758.5453); }
        void main() {
            float id = float(gl_VertexID);
            float duration = emitter.x * mix(0.65, 1.0, randomValue(id + 11.7));
            float age = mod(time + duration * randomValue(id + 23.6), duration);
            float angle = randomValue(id + 3.6) * 6.2831853;
            vec2 direction = vec2(cos(angle), sin(angle));
            life = age / duration;
            variation = randomValue(id + 41.9);
            vec3 p;
            float size = 1.0 - life * 0.65;
            if (profile == 0) {
                float spread = mix(0.1, 0.85, randomValue(id + 17.3));
                vec3 velocity = vec3(direction.x * spread, 0.95 + randomValue(id + 67.1) * 0.5,
                    direction.y * spread) * emitter.y;
                p = velocity * age + vec3(0.0, -1.75 * age * age, 0.0);
            } else {
                // An oval fuel bed and a narrowing column. The sparks drift farther from the logs.
                float radius = sqrt(randomValue(id + 17.3));
                vec2 base = direction * radius * vec2(0.15, 0.17);
                float gust = sin(age * 9.0 + time * 4.7 + angle);
                float rise = age * emitter.y * mix(0.60, 1.36, variation);
                if (profile == 1) {
                    vec2 drift = vec2(gust, cos(age * 7.5 + angle)) * (0.02 + 0.055 * life);
                    vec2 column = base * (1.0 - 0.42 * life) + drift * life;
                    p = vec3(column.x, rise * (1.0 + 0.13 * gust), column.y);
                    size = mix(0.68, 1.24, variation) * (1.0 - 0.46 * life);
                } else {
                    vec2 spark = base + direction * age * 0.16 + vec2(gust * 0.035 * life, 0.0);
                    p = vec3(spark.x, rise - 0.25 * age * age, spark.y);
                    size = mix(0.50, 1.05, variation) * (1.0 - 0.51 * life);
                }
            }
            vec4 world = model * vec4(p, 1.0);
            bool indoors = lightingVolumeMin.w > 0.0 && all(greaterThanEqual(world.xyz, lightingVolumeMin.xyz))
                && all(lessThanEqual(world.xyz, lightingVolumeMax.xyz));
            brightness = indoors ? lightingVolumeMax.w : 1.0;
            gl_Position = viewProjection * world;
            float pixels = emitter.z * emitter.w / max(0.4, gl_Position.w * 0.18);
            if (profile != 0) {
                // On fire emitters, Point Size is the nominal sprite height in centimetres.
                float projectionScale = length(vec3(viewProjection[0][1], viewProjection[1][1], viewProjection[2][1]));
                pixels = emitter.z * 0.005 * viewportHeight * projectionScale / max(0.4, gl_Position.w);
            }
            gl_PointSize = clamp(pixels * size, 1.0, 80.0);
        }
        GLSL;
    private const FRAGMENT = <<<'GLSL'
        #version 410 core
        uniform vec3 color;
        uniform float time;
        uniform int profile;
        in float life;
        in float brightness;
        in float variation;
        out vec4 fragmentColor;
        void main() {
            float alpha;
            vec3 tint;
            if (profile == 1) {
                float height = 1.0 - gl_PointCoord.y;
                float curl = sin(height * 7.6 + time * 8.5 + variation * 19.0);
                float center = 0.5 + (variation - 0.5) * 0.35 * height + curl * 0.13 * height;
                float halfWidth = mix(0.31, 0.012, pow(height, 0.86)) * mix(0.70, 1.12, variation);
                float edge = abs(gl_PointCoord.x - center) / halfWidth;
                float body = (1.0 - smoothstep(0.25, 1.0, edge)) * smoothstep(0.0, 0.20, height);
                float fade = smoothstep(0.0, 0.12, life) * (1.0 - smoothstep(0.48, 1.0, life));
                alpha = body * (1.0 - smoothstep(0.76, 1.0, height)) * fade * mix(0.36, 0.80, variation);
                float heat = (1.0 - smoothstep(0.14, 0.97, height)) * (1.0 - life * 0.65);
                tint = mix(color, vec3(1.0, 0.72, 0.15), heat);
                float core = heat * (1.0 - smoothstep(0.02, 0.65, edge)) * (1.0 - smoothstep(0.17, 0.60, height));
                tint = mix(tint, vec3(1.0, 0.96, 0.65), core);
            } else if (profile == 2) {
                vec2 shape = (gl_PointCoord - vec2(0.5)) * vec2(2.7, 1.9);
                float radius = length(shape);
                alpha = (1.0 - smoothstep(0.10, 1.0, radius)) * (1.0 - smoothstep(0.30, 1.0, life));
                tint = mix(color, vec3(1.0, 0.83, 0.39), (1.0 - life) * (1.0 - clamp(radius, 0.0, 1.0)));
            } else {
                float radius = length(gl_PointCoord - vec2(0.5)) * 2.0;
                alpha = (1.0 - smoothstep(0.1, 1.0, radius)) * (1.0 - life) * 0.87;
                tint = mix(vec3(1.0), color, 0.46 + life * 0.44);
            }
            if (alpha < 0.015) discard;
            fragmentColor = vec4(tint * brightness, alpha);
        }
        GLSL;

    private int $program;
    private int $vao;
    private array $locations = [];

    public function __construct()
    {
        $this->program = Renderer::createProgram(self::VERTEX, self::FRAGMENT);
        glGenVertexArrays(1, $vao);
        $this->vao = $vao;
        foreach (['viewProjection', 'model', 'emitter', 'time', 'seed', 'color', 'profile', 'viewportHeight',
            'lightingVolumeMin', 'lightingVolumeMax'] as $name) {
            $this->locations[$name] = glGetUniformLocation($this->program, $name);
        }
    }

    /**
     * @param list<GPUParticles3D> $emitters
     * @param array{Bounds3D, float}|null $lightingVolume
     */
    public function draw(array $emitters, ViewportProjection $view, float $time, bool $preserveMask, ?array $lightingVolume = null): void
    {
        glUseProgram($this->program);
        glBindVertexArray($this->vao);
        glEnable(GL_PROGRAM_POINT_SIZE);
        glEnable(GL_BLEND);
        glBlendFunc(GL_SRC_ALPHA, GL_ONE_MINUS_SRC_ALPHA);
        glDepthMask(false);
        if ($preserveMask) {
            glColorMask(true, true, true, false);
        }
        $locations = $this->locations;
        glUniform1f($locations['time'], $time);
        glUniform1f($locations['viewportHeight'], $view->bounds->pixels[3]);
        glUniformMatrix4f($locations['viewProjection'], false, $view->matrix);
        if ($lightingVolume === null) {
            glUniform4f($locations['lightingVolumeMin'], 0.0, 0.0, 0.0, 0.0);
        } else {
            [$volume, $brightness] = $lightingVolume;
            $min = $volume->minimum;
            $max = $volume->maximum;
            glUniform4f($locations['lightingVolumeMin'], $min->x, $min->y, $min->z, 1.0);
            // Point colors are already in display space.
            glUniform4f($locations['lightingVolumeMax'], $max->x, $max->y, $max->z, $brightness ** (1.0 / 2.2));
        }
        $pixelScale = $view->bounds->pixels[2] / max(1, $view->bounds->width);
        foreach ($emitters as $emitter) {
            glUniformMatrix4f($locations['model'], false, $emitter->modelMatrix());
            glUniform4f($locations['emitter'], max(0.05, $emitter->lifetime), $emitter->speed, $emitter->pointSize, $pixelScale);
            glUniform1f($locations['seed'], spl_object_id($emitter) * 0.14);
            glUniform3f($locations['color'], ...$emitter->color);
            glUniform1i($locations['profile'], match ($emitter->style) {
                ParticleStyle::Point => 0,
                ParticleStyle::Flame => 1,
                ParticleStyle::Ember => 2,
            });
            glDrawArrays(GL_POINTS, 0, min(32768, $emitter->amount));
        }
        if ($preserveMask) {
            glColorMask(true, true, true, true);
        }
        glDepthMask(true);
        glDisable(GL_BLEND);
        glDisable(GL_PROGRAM_POINT_SIZE);
    }
}
