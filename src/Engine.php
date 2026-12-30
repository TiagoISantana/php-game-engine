<?php

declare(strict_types=1);

namespace GameEngine;

use GameEngine\Rendering\FrameProfiler;
use GameEngine\Rendering\Hud;
use GameEngine\Rendering\Metal\MetalRenderer;
use GameEngine\Rendering\Renderer;
use GameEngine\Rendering\RenderingBackend;
use GameEngine\Rendering\ViewportBounds;
use GameEngine\Rendering\ViewportProjection;
use GameEngine\Scene\Scene;
use GL\VectorGraphics\VGContext;
use RuntimeException;
use Throwable;

final class Engine
{
    /**
     * @param Scene|(callable(): Scene) $scene A fixed scene or a provider called after each update.
     * @param callable(Input, float): void $update Updates the game with delta time in seconds.
     * @param (callable(VGContext, int, int): void)|null $drawOverlay Draws UI in logical window coordinates.
     * @param (callable(): list<ViewportProjection>)|null $viewports Supplies the editor's views after each update.
     * @param (callable(): bool)|null $showFps Whether to show the default FPS counter.
     * @param bool $startMaximized Opens a maximized window and enables the maximize and restore shortcuts.
     * @param (callable(Input): void)|null $onWindowClose Handles a native close request. Call Input::requestClose() to confirm it.
     * @param bool $startFullscreen Opens fullscreen on the primary monitor.
     * @param bool $enableProfiler Enables the F3 frame profiler.
     * @param (callable(): bool)|null $showProfiler Supplies visibility from the editor controls.
     * @param int|(callable(): int) $frameLimit Maximum frames per second. Zero disables the limit.
     * @param RenderingBackend $renderingBackend Metal is available on macOS.
     * @param bool $showRendererStatus Adds the active 3D renderer and any Metal fallback reason to the FPS display.
     */
    public function run(
        Scene|callable $scene,
        callable $update,
        string $title = 'PHP Game Engine',
        int $width = 800,
        int $height = 600,
        ?callable $drawOverlay = null,
        ?callable $viewports = null,
        bool $quitOnEscape = true,
        ?callable $showFps = null,
        bool $startMaximized = false,
        ?callable $onWindowClose = null,
        bool $startFullscreen = false,
        bool $enableProfiler = true,
        ?callable $showProfiler = null,
        int|callable $frameLimit = EngineSettings::DEFAULT_FRAME_LIMIT,
        RenderingBackend $renderingBackend = RenderingBackend::OpenGL,
        bool $showRendererStatus = false,
    ): void {
        if (!glfwInit()) {
            throw new RuntimeException('GLFW could not be initialized.');
        }

        $window = null;
        try {
            glfwWindowHint(GLFW_RESIZABLE, GLFW_TRUE);
            glfwWindowHint(GLFW_MAXIMIZED, $startMaximized && !$startFullscreen ? GLFW_TRUE : GLFW_FALSE);
            glfwWindowHint(GLFW_CONTEXT_VERSION_MAJOR, 4);
            glfwWindowHint(GLFW_CONTEXT_VERSION_MINOR, 1);
            glfwWindowHint(GLFW_OPENGL_PROFILE, GLFW_OPENGL_CORE_PROFILE);
            glfwWindowHint(GLFW_OPENGL_FORWARD_COMPAT, GLFW_TRUE);
            glfwWindowHint(GLFW_SAMPLES, 4);
            glfwWindowHint(GLFW_STENCIL_BITS, 8);

            $monitor = null;
            if ($startFullscreen) {
                $monitor = glfwGetPrimaryMonitor();
                $mode = $monitor ? glfwGetVideoMode($monitor) : null;
                if (!$mode) {
                    throw new RuntimeException('Could not read the primary display mode for fullscreen.');
                }
                $width = $mode->width;
                $height = $mode->height;
                glfwWindowHint(GLFW_REFRESH_RATE, $mode->refreshRate);
            }
            $window = glfwCreateWindow($width, $height, $title, $monitor);
            if (!$window) {
                throw new RuntimeException('The OpenGL window could not be created.');
            }

            glfwMakeContextCurrent($window);
            glfwSwapInterval(0);
            $input = new Input($window);
            $windowCloseRequested = false;
            if ($onWindowClose !== null) {
                glfwSetWindowCloseCallback($window, static function () use ($window, &$windowCloseRequested): void {
                    glfwSetWindowShouldClose($window, GLFW_FALSE);
                    $windowCloseRequested = true;
                });
            }
            $metal = $metalStartupError = null;
            if (PHP_OS_FAMILY === 'Darwin' && $renderingBackend === RenderingBackend::Metal) {
                try {
                    $metal = new MetalRenderer();
                } catch (Throwable $error) {
                    $metalStartupError = 'Metal initialization failed. ' . $error->getMessage();
                    fwrite(STDERR, 'Metal initialization: ' . $error->getMessage() . PHP_EOL);
                }
            }
            $renderer = $metal ?? new Renderer();
            $hud = new Hud();
            $profiler = new FrameProfiler();
            $overlay = static function (VGContext $context, int $w, int $h) use ($drawOverlay, $profiler): void {
                if ($drawOverlay !== null) {
                    $context->save();
                    $drawOverlay($context, $w, $h);
                    $context->restore();
                }
                $profiler->draw($context, $w, $h);
            };

            $lastFrame = $fpsSampleStart = glfwGetTime();
            $frameDeadline = $lastFrame;
            $lastLimit = 0;
            $framesSinceSample = 0;
            $fpsLabel = '-- FPS';

            while (!glfwWindowShouldClose($window)) {
                glfwPollEvents();
                if ($windowCloseRequested && $onWindowClose !== null) {
                    $windowCloseRequested = false;
                    $input->endFrame();
                    $onWindowClose($input);
                }
                if (glfwWindowShouldClose($window) || ($quitOnEscape && $input->wasPressed(GLFW_KEY_ESCAPE))) {
                    break;
                }

                if ($startMaximized && !$startFullscreen && $this->maximizeShortcutPressed($input)) {
                    if (glfwGetWindowAttrib($window, GLFW_MAXIMIZED) === GLFW_TRUE) {
                        glfwRestoreWindow($window);
                    } else {
                        glfwMaximizeWindow($window);
                    }
                }

                $windowSize = $input->viewportSize();
                [$windowWidth, $windowHeight, $framebufferWidth, $framebufferHeight] = $windowSize;
                if ($framebufferWidth === 0 || $framebufferHeight === 0 || $windowWidth === 0 || $windowHeight === 0
                    || glfwGetWindowAttrib($window, GLFW_ICONIFIED) === GLFW_TRUE) {
                    $input->endFrame();
                    glfwWaitEvents();
                    $lastFrame = $fpsSampleStart = glfwGetTime();
                    $lastLimit = 0;
                    $framesSinceSample = 0;
                    $fpsLabel = '-- FPS';
                    continue;
                }

                $now = glfwGetTime();
                $sampleDuration = $now - $fpsSampleStart;
                if ($sampleDuration >= 0.5) {
                    $fpsLabel = sprintf('%d FPS', round($framesSinceSample / $sampleDuration));
                    $fpsSampleStart = $now;
                    $framesSinceSample = 0;
                }

                // Cap the update step so a stalled frame cannot teleport objects across the scene.
                $frameTime = $now - $lastFrame;
                if ($enableProfiler && $showProfiler === null && $input->wasPressed(GLFW_KEY_F3)) {
                    $profiler->visible = !$profiler->visible;
                }
                $updateStarted = hrtime(true);
                $update($input, min($frameTime, 0.1));
                if ($showProfiler !== null) {
                    $profiler->visible = $enableProfiler && $showProfiler();
                }
                $updateMs = (hrtime(true) - $updateStarted) / 1e6;
                $lastFrame = $now;
                $input->endFrame();

                $activeScene = $scene instanceof Scene ? $scene : $scene();
                if ($viewports === null) {
                    $bounds = new ViewportBounds($activeScene->viewportLeftInset, 0,
                        $activeScene->viewportWidth($windowWidth), $windowHeight, $windowSize);
                    $views = [ViewportProjection::perspective($activeScene, $bounds, $activeScene->activeCamera())];
                } else {
                    $views = $viewports();
                }
                $renderStarted = hrtime(true);
                $renderer->draw($activeScene, $views, $now, $framebufferWidth, $framebufferHeight);
                if ($profiler->visible) {
                    $profiler->record($frameTime * 1000, $updateMs, (hrtime(true) - $renderStarted) / 1e6,
                        $renderer->drawStats(), iterator_count($activeScene->entities()));
                }
                glViewport(0, 0, $framebufferWidth, $framebufferHeight);
                $fps = $showFps === null || $showFps() ? $fpsLabel : '';
                $showBackend = $showRendererStatus && $fps !== '';
                $fallbackReason = $showBackend ? ($metal?->fallbackReason() ?? $metalStartupError) : null;
                $backend = $showBackend
                    ? ($metal !== null && $fallbackReason === null ? RenderingBackend::Metal : RenderingBackend::OpenGL)
                    : null;
                $shaderError = $metal === null ? $renderer->shaderError() : $metal->shaderError(includeFallback: !$showBackend);
                $status = $shaderError ?? $renderer->textureError()
                    ?? (!$showBackend && $metalStartupError !== null ? 'Metal unavailable. OpenGL active.' : $activeScene->status);
                $hud->draw($fps, $status, $windowWidth, $windowHeight, $framebufferWidth / $windowWidth, $overlay,
                    $backend, $fallbackReason);
                glfwSwapBuffers($window);
                ++$framesSinceSample;

                $limit = is_int($frameLimit) ? $frameLimit : $frameLimit();
                if ($limit > 0) {
                    // Carry the deadline forward so late wake-ups do not reduce the target rate.
                    $scheduledStart = $limit === $lastLimit ? $frameDeadline : $now;
                    // Reset after an over-budget frame so future frames do not try to catch up.
                    $frameDeadline = max($scheduledStart + 1.0 / $limit, glfwGetTime());
                    while (!$windowCloseRequested && !glfwWindowShouldClose($window)
                        && ($remaining = $frameDeadline - glfwGetTime()) > 0.0) {
                        glfwWaitEventsTimeout($remaining);
                    }
                }
                $lastLimit = $limit;
            }
        } finally {
            unset($hud, $renderer, $metal);
            if ($window) {
                glfwDestroyWindow($window);
            }
            glfwTerminate();
        }
    }

    private function maximizeShortcutPressed(Input $input): bool
    {
        foreach ($input->keyPresses() as [$key, $modifiers]) {
            if ($key === GLFW_KEY_F11
                || (PHP_OS_FAMILY === 'Darwin' && $key === GLFW_KEY_F && $modifiers === (GLFW_MOD_CONTROL | GLFW_MOD_SUPER))) {
                return true;
            }
        }

        return false;
    }
}
