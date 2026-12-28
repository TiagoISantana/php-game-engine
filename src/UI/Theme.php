<?php

declare(strict_types=1);

namespace GameEngine\UI;

use GameEngine\Rendering\Hud;
use GL\VectorGraphics\VGContext;

final class Theme
{
    public function __construct(
        public array $face = [34, 46, 64, 240],
        public array $hover = [56, 74, 99, 250],
        public array $accent = [97, 178, 255, 255],
        public array $text = [238, 243, 250, 255],
        public array $muted = [155, 173, 196, 255],
        public float $radius = 4.0,
    ) {
    }

    public function box(VGContext $context, array $bounds, array $color): void
    {
        if ($bounds[2] <= 0.0 || $bounds[3] <= 0.0) {
            return;
        }
        $context->beginPath();
        $context->roundedRect(...[...$bounds, $this->radius]);
        $context->fillColori(...$color);
        $context->fill();
    }

    public function label(VGContext $context, array $bounds, string $text, bool $enabled = true): void
    {
        [$x, $y, $width, $height] = $bounds;
        $characters = max(0, (int) floor(($width - 16.0) / 8.0));
        $text = strlen($text) > $characters && $characters > 3
            ? substr($text, 0, $characters - 3) . '...' : substr($text, 0, $characters);
        Hud::drawBitmapText($context, $text, (int) ($x + 8), (int) ($y + ($height - 10) / 2), 2, $enabled ? $this->text : $this->muted);
    }
}
