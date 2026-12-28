<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GameEngine\Scene\CameraEffect;
use GameEngine\Scene\GlobalLighting;
use GL\Math\Mat4;
use RuntimeException;

/** @internal Depth-aware effects composited separately for each viewport. */
final class PostProcessing
{
    public const PSX_HEIGHT = 240;

    private const VERTEX = <<<'GLSL'
        #version 410 core
        out vec2 uv;
        const vec2 vertices[3] = vec2[3](vec2(-1, -1), vec2(3, -1), vec2(-1, 3));
        void main() {
            vec2 p = vertices[gl_VertexID];
            uv = p * 0.5 + 0.5;
            gl_Position = vec4(p, 0.0, 1.0);
        }
        GLSL;
    private const FRAGMENT = "#version 410 core\n#define PSX_HEIGHT " . self::PSX_HEIGHT . ".0\n" . <<<'GLSL'
        uniform sampler2D sceneColor;
        uniform sampler2D sceneDepth;
        uniform vec4 viewportRect;
        uniform vec2 pixel;
        uniform mat4 viewProjection;
        uniform mat4 inverseViewProjection;
        uniform vec3 eye;
        uniform vec3 fogColor;
        uniform vec4 environment;
        uniform vec3 effectRanges;
        uniform vec2 post;
        uniform int cameraEffect;
        uniform float effectTime;
        in vec2 uv;
        out vec4 fragmentColor;

        const int BLACK_AND_WHITE = 1;
        const int SEPIA = 2;
        const int STATIC_NOISE = 3;
        const int SWIRL = 4;
        const int PSX = 5;
        const float bayer[16] = float[16](0, 8, 2, 10, 12, 4, 14, 6, 3, 11, 1, 9, 15, 7, 13, 5);

        vec2 textureUV(vec2 local) {
            return viewportRect.xy + clamp(local, pixel * 0.5, vec2(1.0) - pixel * 0.5) * viewportRect.zw;
        }
        vec2 cameraGrid(float lines) {
            return max(vec2(1.0), floor(min(1.0, lines * pixel.y) / pixel + 0.5));
        }
        vec2 cameraSample(vec2 local) {
            if (cameraEffect == PSX) {
                vec2 grid = cameraGrid(PSX_HEIGHT);
                return (floor(local * grid) + 0.5) / grid;
            }
            if (cameraEffect == SWIRL) {
                float aspect = pixel.y / pixel.x;
                vec2 scale = vec2(aspect, 1.0);
                vec2 offset = (local - 0.5) * scale;
                float radius = 0.49 * min(aspect, 1.0);
                float falloff = 1.0 - smoothstep(0.0, radius, length(offset));
                float angle = (3.5 + 0.45 * sin(effectTime * 1.2)) * falloff * falloff;
                float c = cos(angle);
                float s = sin(angle);
                return mat2(c, s, -s, c) * offset / scale + 0.5;
            }
            return local;
        }
        float noise(vec2 cell) {
            return fract(sin(dot(cell, vec2(12.9898, 78.233))) * 43758.5453);
        }
        vec3 applyCameraEffect(vec3 color, vec2 local) {
            if (cameraEffect == BLACK_AND_WHITE) {
                return vec3(dot(color, vec3(0.2126, 0.7152, 0.0722)));
            }
            if (cameraEffect == SEPIA) {
                return vec3(dot(color, vec3(0.393, 0.769, 0.189)),
                    dot(color, vec3(0.349, 0.686, 0.168)), dot(color, vec3(0.272, 0.534, 0.131)));
            }
            if (cameraEffect == STATIC_NOISE) {
                vec2 cell = floor(local * cameraGrid(340.0));
                float frame = floor(mod(effectTime, 300.0) * 24.0);
                float snow = noise(cell + vec2(frame * 11.0, frame * 7.0));
                float line = noise(vec2(cell.y, frame));
                return mix(color, vec3(snow), 0.32) + (line - 0.5) * 0.10;
            }
            if (cameraEffect == PSX) {
                ivec2 cell = ivec2(mod(floor(local * cameraGrid(PSX_HEIGHT)), 4.0));
                float threshold = (bayer[cell.y * 4 + cell.x] + 0.5) / 16.0;
                return floor(clamp(color, 0.0, 1.0) * 31.0 + threshold) / 31.0;
            }
            return color;
        }
        vec3 position(vec2 local, float depth) {
            vec4 p = inverseViewProjection * vec4(local * 2.0 - 1.0, depth * 2.0 - 1.0, 1.0);
            return p.xyz / p.w;
        }
        float depthAt(vec2 local) {
            return texture(sceneDepth, textureUV(local)).r;
        }
        bool inside(vec2 local) {
            return all(greaterThan(local, vec2(0.0))) && all(lessThan(local, vec2(1.0)));
        }
        const vec2 ring[8] = vec2[8](
            vec2(1,0), vec2(.707,.707), vec2(0,1), vec2(-.707,.707),
            vec2(-1,0), vec2(-.707,-.707), vec2(0,-1), vec2(.707,-.707)
        );
        vec3 neighborOffset(vec2 local, vec3 p) {
            if (!inside(local)) return vec3(0.0);
            float depth = depthAt(local);
            return depth < 0.999999 ? position(local, depth) - p : vec3(0.0);
        }
        vec3 normalAt(vec2 local, vec3 p) {
            vec3 left = -neighborOffset(local - vec2(pixel.x, 0.0), p);
            vec3 right = neighborOffset(local + vec2(pixel.x, 0.0), p);
            vec3 down = -neighborOffset(local - vec2(0.0, pixel.y), p);
            vec3 up = neighborOffset(local + vec2(0.0, pixel.y), p);
            float l = length(left), r = length(right), d = length(down), u = length(up);
            vec3 x = r > 0.0 && (l == 0.0 || r < l) ? right : left;
            vec3 y = u > 0.0 && (d == 0.0 || u < d) ? up : down;
            vec3 normal = cross(x, y);
            normal /= max(length(normal), 1e-8);
            return dot(normal, eye - p) < 0.0 ? -normal : normal;
        }

        bool projectRayPoint(vec3 p, out vec2 local, out float depth) {
            vec4 clip = viewProjection * vec4(p, 1.0);
            if (clip.w <= 0.0) return false;
            vec3 projected = clip.xyz / clip.w * 0.5 + 0.5;
            local = projected.xy;
            depth = projected.z;
            return inside(local) && depth > 0.0 && depth < 1.0;
        }

        vec3 screenReflection(vec3 p, vec3 normal, vec3 base, float amount) {
            vec3 ray = reflect(normalize(p - eye), normal);
            vec3 start = p + normal * 0.05;
            float distanceLimit = effectRanges.z;
            float previous = 0.06;
            for (int i = 1; i <= 24; ++i) {
                float fraction = float(i) / 24.0;
                float travelled = 0.06 + (distanceLimit - 0.06) * mix(fraction, fraction * fraction, 0.72);
                vec2 local;
                float rayDepth;
                if (!projectRayPoint(start + ray * travelled, local, rayDepth)) break;
                float sampleDepth = depthAt(local);
                if (sampleDepth >= 0.999999 || rayDepth <= sampleDepth) {
                    previous = travelled;
                    continue;
                }
                // Refine the crossing instead of reflecting the closest coarse march sample.
                float low = previous;
                float high = travelled;
                previous = travelled;
                for (int step = 0; step < 5; ++step) {
                    float middle = (low + high) * 0.5;
                    if (projectRayPoint(start + ray * middle, local, rayDepth) && rayDepth > depthAt(local)) {
                        high = middle;
                    } else {
                        low = middle;
                    }
                }
                vec3 rayHit = start + ray * high;
                if (!projectRayPoint(rayHit, local, rayDepth)) continue;
                sampleDepth = depthAt(local);
                if (sampleDepth >= 0.999999) continue;
                vec3 hit = position(local, sampleDepth);
                if (length(hit - rayHit) > 0.12 + high * 0.014 || length(hit - p) < 0.16) continue;
                vec2 margin = min(local, 1.0 - local);
                float edge = smoothstep(0.0, 0.12, min(margin.x, margin.y));
                float fade = 1.0 - smoothstep(distanceLimit * 0.65, distanceLimit, high);
                return mix(base, texture(sceneColor, textureUV(local)).rgb, amount * edge * fade);
            }
            return base;
        }

        float diffuseInfluence(vec2 nearby, vec3 p, vec3 normal, float radius) {
            if (!inside(nearby)) return 0.0;
            float depth = depthAt(nearby);
            if (depth >= 0.999999) return 0.0;
            vec3 delta = position(nearby, depth) - p;
            float distance = length(delta);
            float cosine = max(0.0, dot(normal, delta) / max(distance, 0.001) - 0.06);
            return cosine * (1.0 - smoothstep(radius * 0.12, radius, distance));
        }

        vec3 screenDiffuse(vec2 local, vec3 p, vec3 normal, vec3 color) {
            float viewDepth = (viewProjection * vec4(p, 1.0)).w;
            float focal = length(vec3(viewProjection[0][1], viewProjection[1][1], viewProjection[2][1]));
            vec2 radiusPixels = clamp(focal * effectRanges.xy * 0.5 / (max(0.2, viewDepth) * pixel.y), 2.0, 96.0);
            float occlusion = 0.0;
            vec3 bounce = vec3(0.0);
            for (int i = 0; i < 8; ++i) {
                for (int ringIndex = 0; ringIndex < 2; ++ringIndex) {
                    float distanceFraction = ringIndex == 0 ? 0.38 : 0.9;
                    vec2 direction = ringIndex == 0 ? ring[i] : normalize(ring[i] + ring[(i + 1) % 8]);
                    vec2 offset = direction * pixel;
                    if (environment.y > 0.0) {
                        vec2 nearby = local + offset * max(1.0, radiusPixels.x * distanceFraction);
                        occlusion += diffuseInfluence(nearby, p, normal, effectRanges.x);
                    }
                    if (environment.z > 0.0) {
                        vec2 nearby = local + offset * max(1.0, radiusPixels.y * distanceFraction);
                        float influence = diffuseInfluence(nearby, p, normal, effectRanges.y);
                        if (influence > 0.0) bounce += texture(sceneColor, textureUV(nearby)).rgb * influence;
                    }
                }
            }
            return color * (1.0 - environment.y * clamp(occlusion * 0.13, 0.0, 0.65)) + bounce * (environment.z * 0.065);
        }

        void main() {
            vec2 local = cameraSample(uv);
            vec4 surface = texture(sceneColor, textureUV(local));
            vec3 color = surface.rgb;
            float depth = depthAt(local);
            if (depth < 0.999999 && any(greaterThan(environment, vec4(0.0)))) {
                vec3 p = position(local, depth);
                bool diffuseEffects = environment.y + environment.z > 0.0;
                bool reflectSurface = environment.w > 0.0 && surface.a > 0.01;
                if (diffuseEffects || reflectSurface) {
                    vec3 normal = normalAt(local, p);
                    if (dot(normal, normal) > 0.5) {
                        if (diffuseEffects) color = screenDiffuse(local, p, normal, color);
                        if (reflectSurface) color = screenReflection(p, normal, color, environment.w * surface.a);
                    }
                }
                color = mix(color, fogColor, 1.0 - exp(-length(p - eye) * environment.x));
            }
            if (post.x > 0.0) {
                vec3 glow = vec3(0.0);
                for (int i = 0; i < 8; ++i) {
                    vec3 nearColor = texture(sceneColor, textureUV(local + ring[i] * pixel * 4.0)).rgb;
                    vec3 farColor = texture(sceneColor, textureUV(local + ring[i] * pixel * 10.0)).rgb;
                    glow += max(nearColor - 0.66, vec3(0.0)) + 0.5 * max(farColor - 0.66, vec3(0.0));
                }
                color += glow * (post.x / 8.0);
            }
            color *= 1.0 - post.y * 0.6 * smoothstep(0.23, 0.78, length(uv - 0.5));
            color = applyCameraEffect(color, local);
            fragmentColor = vec4(clamp(color, 0.0, 1.0), 1.0);
        }
        GLSL;

    private const UPSCALE = <<<'GLSL'
        #version 410 core
        uniform sampler2D image;
        in vec2 uv;
        out vec4 fragmentColor;
        void main() {
            fragmentColor = texture(image, uv);
        }
        GLSL;

    private int $framebuffer;
    private int $color;
    private int $depth;
    private int $vao;
    private int $program;
    private int $width = 0;
    private int $height = 0;
    private array $uniforms = [];
    private ?int $upscaleFramebuffer = null;
    private int $upscaleTexture;
    private int $upscaleProgram;
    private array $upscaleSize = [0, 0];

    public function __construct()
    {
        $this->program = Renderer::createProgram(self::VERTEX, self::FRAGMENT);
        foreach (['sceneColor', 'sceneDepth', 'viewportRect', 'pixel', 'viewProjection', 'inverseViewProjection',
            'eye', 'fogColor', 'environment', 'effectRanges', 'post', 'cameraEffect', 'effectTime'] as $name) {
            $this->uniforms[$name] = glGetUniformLocation($this->program, $name);
        }
        glGenTextures(2, $color, $depth);
        glGenFramebuffers(1, $framebuffer);
        glGenVertexArrays(1, $vao);
        [$this->color, $this->depth, $this->framebuffer, $this->vao] = [$color, $depth, $framebuffer, $vao];
    }

    /** @param list<ViewportProjection> $views */
    public static function enabled(?GlobalLighting $lighting, array $views): bool
    {
        if ($lighting !== null && $lighting->enabled && ($lighting->fogDensity > 0.0
            || $lighting->ambientOcclusion > 0.0 || $lighting->indirectLight > 0.0 || $lighting->screenReflections > 0.0
            || $lighting->bloom > 0.0 || $lighting->vignette > 0.0)) {
            return true;
        }
        foreach ($views as $view) {
            if ($view->cameraEffect !== CameraEffect::Normal) {
                return true;
            }
        }
        return false;
    }

    public function begin(int $width, int $height): void
    {
        glBindFramebuffer(GL_FRAMEBUFFER, $this->framebuffer);
        if ($this->width === $width && $this->height === $height) {
            return;
        }
        glBindTexture(GL_TEXTURE_2D, $this->color);
        glTexImage2D(GL_TEXTURE_2D, 0, GL_RGBA8, $width, $height, 0, GL_RGBA, GL_UNSIGNED_BYTE, null);
        self::textureParameters(GL_LINEAR);
        glFramebufferTexture2D(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_TEXTURE_2D, $this->color, 0);
        glBindTexture(GL_TEXTURE_2D, $this->depth);
        glTexImage2D(GL_TEXTURE_2D, 0, GL_DEPTH_COMPONENT24, $width, $height, 0, GL_DEPTH_COMPONENT, GL_UNSIGNED_INT, null);
        self::textureParameters(GL_NEAREST);
        glFramebufferTexture2D(GL_FRAMEBUFFER, GL_DEPTH_ATTACHMENT, GL_TEXTURE_2D, $this->depth, 0);
        glBindTexture(GL_TEXTURE_2D, 0);
        if (glCheckFramebufferStatus(GL_FRAMEBUFFER) !== GL_FRAMEBUFFER_COMPLETE) {
            glBindFramebuffer(GL_FRAMEBUFFER, 0);
            throw new RuntimeException('Post-processing framebuffer is incomplete.');
        }
        $this->width = $width;
        $this->height = $height;
    }

    /**
     * @param list<ViewportProjection> $views
     * @param array{int, int, int, int}|null $displayViewport
     */
    public function composite(array $views, ?GlobalLighting $lighting, float $time, ?array $displayViewport = null): void
    {
        if ($displayViewport === null) {
            glBindFramebuffer(GL_FRAMEBUFFER, 0);
        } else {
            $this->beginUpscale();
        }
        glClear(GL_COLOR_BUFFER_BIT | GL_DEPTH_BUFFER_BIT | GL_STENCIL_BUFFER_BIT);
        glDisable(GL_DEPTH_TEST);
        glUseProgram($this->program);
        $locations = $this->uniforms;
        glActiveTexture(GL_TEXTURE0);
        glBindTexture(GL_TEXTURE_2D, $this->color);
        glActiveTexture(GL_TEXTURE1);
        glBindTexture(GL_TEXTURE_2D, $this->depth);
        glUniform1i($locations['sceneColor'], 0);
        glUniform1i($locations['sceneDepth'], 1);
        glUniform3f($locations['fogColor'], ...($lighting?->fogColor ?? [0.0, 0.0, 0.0]));
        glUniform1f($locations['effectTime'], $time);
        glBindVertexArray($this->vao);
        foreach ($views as $view) {
            [$x, $y, $width, $height] = $view->bounds->pixels;
            glViewport($x, $y, $width, $height);
            glUniform4f($locations['viewportRect'], $x / $this->width, $y / $this->height, $width / $this->width, $height / $this->height);
            glUniform2f($locations['pixel'], 1.0 / max(1, $width), 1.0 / max(1, $height));
            glUniformMatrix4f($locations['viewProjection'], false, $view->matrix);
            glUniformMatrix4f($locations['inverseViewProjection'], false, Mat4::inverted($view->matrix));
            glUniform3f($locations['eye'], $view->eye->x, $view->eye->y, $view->eye->z);
            if ($view->kind === ViewportKind::Perspective && $lighting?->enabled) {
                glUniform4f($locations['environment'], $lighting->fogDensity, $lighting->ambientOcclusion,
                    $lighting->indirectLight, $lighting->screenReflections);
                glUniform3f($locations['effectRanges'], max(0.25, min(4.0, $lighting->ssaoRadius)),
                    max(0.25, min(5.0, $lighting->ssilRadius)), max(2.0, min(32.0, $lighting->ssrDistance)));
                glUniform2f($locations['post'], $lighting->bloom, $lighting->vignette);
            } else {
                glUniform4f($locations['environment'], 0.0, 0.0, 0.0, 0.0);
                glUniform2f($locations['post'], 0.0, 0.0);
            }
            glUniform1i($locations['cameraEffect'], match ($view->cameraEffect) {
                CameraEffect::Normal => 0,
                CameraEffect::BlackAndWhite => 1,
                CameraEffect::Sepia => 2,
                CameraEffect::StaticNoise => 3,
                CameraEffect::Swirl => 4,
                CameraEffect::Psx => 5,
            });
            glDrawArrays(GL_TRIANGLES, 0, 3);
        }
        glActiveTexture(GL_TEXTURE0);
        if ($displayViewport !== null) {
            glBindFramebuffer(GL_FRAMEBUFFER, 0);
            glViewport(...$displayViewport);
            glClear(GL_COLOR_BUFFER_BIT | GL_DEPTH_BUFFER_BIT | GL_STENCIL_BUFFER_BIT);
            glUseProgram($this->upscaleProgram);
            glBindTexture(GL_TEXTURE_2D, $this->upscaleTexture);
            glDrawArrays(GL_TRIANGLES, 0, 3);
        }
    }

    private function beginUpscale(): void
    {
        if ($this->upscaleFramebuffer === null) {
            $this->upscaleProgram = Renderer::createProgram(self::VERTEX, self::UPSCALE);
            glGenFramebuffers(1, $framebuffer);
            glGenTextures(1, $texture);
            $this->upscaleFramebuffer = $framebuffer;
            $this->upscaleTexture = $texture;
        }
        glBindFramebuffer(GL_FRAMEBUFFER, $this->upscaleFramebuffer);
        if ($this->upscaleSize === [$this->width, $this->height]) {
            return;
        }
        glBindTexture(GL_TEXTURE_2D, $this->upscaleTexture);
        glTexImage2D(GL_TEXTURE_2D, 0, GL_RGBA8, $this->width, $this->height, 0, GL_RGBA, GL_UNSIGNED_BYTE, null);
        self::textureParameters(GL_NEAREST);
        glFramebufferTexture2D(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_TEXTURE_2D, $this->upscaleTexture, 0);
        glBindTexture(GL_TEXTURE_2D, 0);
        if (glCheckFramebufferStatus(GL_FRAMEBUFFER) !== GL_FRAMEBUFFER_COMPLETE) {
            glBindFramebuffer(GL_FRAMEBUFFER, 0);
            throw new RuntimeException('PSX output framebuffer is incomplete.');
        }
        $this->upscaleSize = [$this->width, $this->height];
    }

    private static function textureParameters(int $filter): void
    {
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, $filter);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, $filter);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_S, GL_CLAMP_TO_EDGE);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_WRAP_T, GL_CLAMP_TO_EDGE);
    }
}
