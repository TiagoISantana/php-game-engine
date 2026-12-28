<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GameEngine\Scene\GPUParticles3D;

/** @internal Evaluates particle positions and lifetimes on the GPU. */
final class ParticlePass
{
    private const VERTEX = <<<'GLSL'
        #version 410 core
        uniform mat4 transform;
        uniform vec4 emitter;
        uniform float time;
        uniform float seed;
        out float life;
        float randomValue(float id) { return fract(sin(id * 12.9898 + seed) * 43758.5453); }
        void main() {
            float id = float(gl_VertexID);
            float duration = emitter.x * mix(0.65, 1.0, randomValue(id + 11.7));
            float age = mod(time + duration * randomValue(id + 23.6), duration);
            float angle = randomValue(id + 3.6) * 6.2831853;
            float spread = mix(0.1, 0.85, randomValue(id + 17.3));
            vec3 velocity = vec3(cos(angle) * spread, 0.95 + randomValue(id + 67.1) * 0.5, sin(angle) * spread) * emitter.y;
            vec3 p = velocity * age + vec3(0.0, -1.75 * age * age, 0.0);
            life = age / duration;
            gl_Position = transform * vec4(p, 1.0);
            gl_PointSize = clamp(emitter.z * emitter.w * (1.0 - life * 0.65) / max(0.4, gl_Position.w * 0.18), 1.0, 80.0);
        }
        GLSL;
    private const FRAGMENT = <<<'GLSL'
        #version 410 core
        uniform vec3 color;
        in float life;
        out vec4 fragmentColor;
        void main() {
            float radius = length(gl_PointCoord - vec2(0.5)) * 2.0;
            float alpha = (1.0 - smoothstep(0.1, 1.0, radius)) * (1.0 - life) * 0.87;
            if (alpha < 0.015) discard;
            fragmentColor = vec4(mix(vec3(1.0), color, 0.46 + life * 0.44), alpha);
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
        foreach (['transform', 'emitter', 'time', 'seed', 'color'] as $name) {
            $this->locations[$name] = glGetUniformLocation($this->program, $name);
        }
    }

    /** @param list<GPUParticles3D> $emitters */
    public function draw(array $emitters, ViewportProjection $view, float $time, bool $preserveMask): void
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
        $matrix = $view->matrix;
        $pixelScale = $view->bounds->pixels[2] / max(1, $view->bounds->width);
        foreach ($emitters as $emitter) {
            glUniformMatrix4f($locations['transform'], false, $matrix * $emitter->modelMatrix());
            glUniform4f($locations['emitter'], max(0.05, $emitter->lifetime), $emitter->speed, $emitter->pointSize, $pixelScale);
            glUniform1f($locations['seed'], spl_object_id($emitter) * 0.14);
            glUniform3f($locations['color'], ...$emitter->color);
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
