<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GameEngine\Scene\Scene;

/** @internal Renders the scene into the window framebuffer before the HUD. */
interface SceneRenderer
{
    /** @param list<ViewportProjection> $views */
    public function draw(Scene $scene, array $views, float $time, int $width, int $height): void;

    public function shaderError(): ?string;

    public function textureError(): ?string;

    /** @return array{int, int} Draw calls and submitted triangles. */
    public function drawStats(): array;
}
