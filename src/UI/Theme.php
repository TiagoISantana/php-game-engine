<?php

declare(strict_types=1);

namespace GameEngine\UI;

use GameEngine\Rendering\Hud;
use GL\VectorGraphics\VGContext;
use InvalidArgumentException;

final class Theme
{
    public function __construct(
        public array $face = [34, 46, 64, 240],
        public array $hover = [56, 74, 99, 250],
        public array $accent = [97, 178, 255, 255],
        public array $text = [238, 243, 250, 255],
        public array $muted = [155, 173, 196, 255],
        public float $radius = 4.0,
        public int $textPixelSize = 2,
    ) {
    }

    public static function fromRecord(array $record): self
    {
        $theme = new self();
        foreach (['face', 'hover', 'accent', 'text', 'muted'] as $key) {
            $color = $record[$key] ?? $theme->{$key};
            if (!is_array($color) || !array_is_list($color) || count($color) !== 4) {
                throw new InvalidArgumentException('Theme colors need red, green, blue and alpha.');
            }
            foreach ($color as $channel) {
                if (!is_int($channel) || $channel < 0 || $channel > 255) {
                    throw new InvalidArgumentException('Theme colors need whole numbers from 0 to 255.');
                }
            }
            $theme->{$key} = $color;
        }
        $radius = $record['radius'] ?? $theme->radius;
        $size = $record['textPixelSize'] ?? $theme->textPixelSize;
        if ((!is_int($radius) && !is_float($radius)) || !is_finite($radius) || $radius < 0.0 || !is_int($size) || $size < 1) {
            throw new InvalidArgumentException('Choose a nonnegative corner radius and a positive text pixel size.');
        }
        $theme->radius = $radius;
        $theme->textPixelSize = $size;
        return $theme;
    }

    public function definition(): array
    {
        return get_object_vars($this);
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
        $pixelSize = max(1, $this->textPixelSize);
        $characters = max(0, (int) floor(($width - 16.0) / (4 * $pixelSize)));
        $text = strlen($text) > $characters && $characters > 3
            ? substr($text, 0, $characters - 3) . '...' : substr($text, 0, $characters);
        Hud::drawBitmapText($context, $text, (int) ($x + 8), (int) ($y + ($height - 5 * $pixelSize) / 2),
            $pixelSize, $enabled ? $this->text : $this->muted);
    }
}
