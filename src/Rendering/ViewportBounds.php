<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

/** @internal A viewport in window coordinates and its matching OpenGL rectangle. */
final class ViewportBounds
{
    /** @var array{int, int, int, int} Left, bottom, width, and height in framebuffer pixels. */
    public readonly array $pixels;

    /** @param array{int, int, int, int} $window Logical window size and framebuffer size. */
    public function __construct(
        public readonly int $left,
        public readonly int $top,
        public readonly int $width,
        public readonly int $height,
        array $window,
    ) {
        [$windowWidth, $windowHeight, $framebufferWidth, $framebufferHeight] = $window;
        $xScale = $framebufferWidth / $windowWidth;
        $yScale = $framebufferHeight / $windowHeight;
        $leftPixel = (int) round($left * $xScale);
        $rightPixel = (int) round(($left + $width) * $xScale);
        $topPixel = (int) round($top * $yScale);
        $bottomPixel = (int) round(($top + $height) * $yScale);
        $this->pixels = [$leftPixel, $framebufferHeight - $bottomPixel, max(1, $rightPixel - $leftPixel), max(1, $bottomPixel - $topPixel)];
    }

    public function aspect(): float
    {
        return $this->pixels[2] / $this->pixels[3];
    }

    public function contains(float $x, float $y): bool
    {
        return $x >= $this->left && $x < $this->left + $this->width
            && $y >= $this->top && $y < $this->top + $this->height;
    }
}
