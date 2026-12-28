<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Rendering\Hud;
use GL\VectorGraphics\VGContext;
use RuntimeException;

/** @internal Drawing and field controls shared by the animation workspaces. */
final class AnimationUi
{
    public const FRAME_RATE = 30;
    public const PANEL = [30, 37, 50, 255];
    public const BODY = [21, 27, 38, 255];
    public const LINE = [62, 74, 91, 255];
    public const TEXT = [230, 239, 252, 255];
    public const MUTED = [156, 179, 206, 255];
    public const ACCENT = [96, 178, 255, 255];
    public const WARM = [255, 188, 109, 255];

    public static function rect(VGContext $context, float $x, float $y, float $w, float $h, array $color, float $radius = 0): void
    {
        if ($w <= 0 || $h <= 0) {
            return;
        }
        $context->beginPath();
        $context->roundedRect($x, $y, $w, $h, $radius);
        $context->fillColori(...$color);
        $context->fill();
    }

    public static function text(VGContext $context, string $label, float $x, float $y, int $width, array $color = self::TEXT): void
    {
        $limit = intdiv(max(0, $width), 8);
        if ($limit === 0) {
            return;
        }
        if (strlen($label) > $limit) {
            $label = $limit > 3 ? substr($label, 0, $limit - 3) . '...' : substr($label, 0, $limit);
        }
        Hud::drawBitmapText($context, $label, (int) $x, (int) $y, 2, $color);
    }

    /** @param array{float, float, float, float} $bounds */
    public static function button(VGContext $context, array $bounds, string $label, bool $active = false, bool $enabled = true): void
    {
        [$x, $y, $w, $h] = $bounds;
        $background = $active ? [47, 104, 169, 255] : [44, 54, 72, 255];
        self::rect($context, $x, $y, $w, $h, $background, 4);
        self::text($context, $label, $x + 8, $y + ($h - 10) / 2, (int) $w - 14, $enabled ? self::TEXT : self::MUTED);
    }

    /** @param array{float, float, float, float} $bounds */
    public static function hit(array $bounds, float $x, float $y): bool
    {
        return $x >= $bounds[0] && $x < $bounds[0] + $bounds[2] && $y >= $bounds[1] && $y < $bounds[1] + $bounds[3];
    }

    public static function number(float $value): string
    {
        return $value === 0.0 ? '0' : sprintf('%.6G', $value);
    }

    /** @param Closure(float): void $apply */
    public static function numericField(string $title, string $hint, float $value, Closure $apply): TextDialog
    {
        $display = self::number($value);
        return new TextDialog($title, $hint, 'Apply', static function (string $input) use ($apply, $display, $value): void {
            if (!is_numeric($input) || !is_finite((float) $input)) {
                throw new RuntimeException('Enter a finite number.');
            }
            $apply($input === $display ? $value : (float) $input);
        }, path: $display, placeholder: 'Enter a number');
    }
}
