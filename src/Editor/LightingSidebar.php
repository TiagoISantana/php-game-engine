<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Rendering\Hud;
use GameEngine\Scene\GlobalLighting;
use GL\VectorGraphics\VGContext;

/** @internal Live controls for the editor's global lighting. */
final class LightingSidebar
{
    private const PADDING = 12;
    private const ROW_HEIGHTS = ['section' => 23, 'toggle' => 29, 'slider' => 32, 'color' => 43, 'skyImage' => 34, 'reset' => 36];
    private const ROWS = [
        ['toggle', 'Lighting enabled', 'enabled'],
        ['section', 'Fog'],
        ['slider', 'Fog density', 'fogDensity', 0.0, 0.22],
        ['color', 'Fog color', 'fogColor'],
        ['section', 'Sky'],
        ['skyImage', 'Load HDR or JPEG'],
        ['color', 'Sky color', 'skyColor'],
        ['section', 'Sun'],
        ['slider', 'Intensity', 'sunIntensity', 0.0, 4.0],
        ['slider', 'Azimuth', 'azimuth', 0.0, 360.0],
        ['slider', 'Elevation', 'elevation', 5.0, 90.0],
        ['color', 'Sun color', 'sunColor'],
        ['slider', 'Specular', 'specular', 0.0, 1.0],
        ['section', 'Ambient'],
        ['slider', 'Intensity', 'ambientIntensity', 0.0, 2.0],
        ['color', 'Ground color', 'groundColor'],
        ['section', 'Shadows'],
        ['toggle', 'Cast shadows', 'shadows'],
        ['slider', 'Strength', 'shadowStrength', 0.0, 1.0],
        ['slider', 'Softness', 'shadowSoftness', 0.0, 5.0],
        ['slider', 'Camera radius', 'shadowDistance', 0.0, 200.0],
        ['section', 'Ray-Traced Shadows'],
        ['toggle', 'Enabled', 'rayTracedShadows'],
        ['slider', 'Strength', 'rayShadowStrength', 0.0, 1.0],
        ['slider', 'Camera radius', 'rayShadowDistance', 4.0, 80.0],
        ['slider', 'Local lights', 'rayShadowLightLimit', 1.0, 4.0, 1.0],
        ['section', 'View'],
        ['slider', 'Exposure EV', 'exposure', -3.0, 3.0],
        ['section', 'Screen-space lighting'],
        ['slider', 'SSR strength', 'screenReflections', 0.0, 1.0],
        ['slider', 'SSR distance', 'ssrDistance', 2.0, 32.0],
        ['slider', 'SSAO strength', 'ambientOcclusion', 0.0, 1.0],
        ['slider', 'SSAO radius', 'ssaoRadius', 0.25, 4.0],
        ['slider', 'SSIL strength', 'indirectLight', 0.0, 1.0],
        ['slider', 'SSIL radius', 'ssilRadius', 0.25, 5.0],
        ['section', 'World-space lighting'],
        ['slider', 'SDFGI strength', 'sdfgiStrength', 0.0, 1.0],
        ['slider', 'SDFGI range', 'sdfgiRange', 4.0, 40.0],
        ['section', 'Post-processing'],
        ['slider', 'Bloom', 'bloom', 0.0, 2.0],
        ['slider', 'Vignette', 'vignette', 0.0, 1.0],
        ['reset', 'Reset lighting'],
    ];
    private const CHANNEL_COLORS = [[224, 99, 95, 255], [104, 200, 124, 255], [101, 157, 244, 255]];

    private int $left = 0;
    private int $windowWidth = 0;
    private int $windowHeight = 0;
    private int $top = 0;
    private int $contentHeight = 16;
    private float $scroll = 0.0;

    /** @var array{string, int|null, float, float, int, int, float}|null */
    private ?array $slider = null;

    /**
     * @param Closure(bool): void $editSkyImage
     * @param (Closure(): void)|null $onChange
     */
    public function __construct(
        private GlobalLighting $lighting,
        private readonly Closure $editSkyImage,
        private readonly ?Closure $onChange = null,
    ) {
        foreach (self::ROWS as [$type]) {
            $this->contentHeight += self::ROW_HEIGHTS[$type];
        }
    }

    public function setLighting(GlobalLighting $lighting): void
    {
        $this->lighting = $lighting;
    }

    public function layout(int $left, int $top, int $width, int $height): void
    {
        $this->left = $left;
        $this->windowWidth = $width;
        $this->windowHeight = $height;
        $this->top = $top;
        $this->scroll = min($this->scroll, $this->maxScroll());
    }

    public function handleScroll(float $wheel): void
    {
        $this->scroll = max(0.0, min($this->maxScroll(), $this->scroll - $wheel * 34.0));
    }

    public function scrollToTop(): void
    {
        $this->scroll = 0.0;
    }

    public function acceptsSkyImageDrop(float $y): bool
    {
        foreach ($this->rows() as [$top, $height, [$type]]) {
            if ($type === 'skyImage') {
                return $y >= max($top, $this->top) && $y < $top + $height;
            }
        }
        return false;
    }

    public function handlePress(float $x, float $y): void
    {
        foreach ($this->rows() as [$top, $height, $row]) {
            if ($y < $top || $y >= $top + $height) {
                continue;
            }
            [$type, , $property] = array_pad($row, 3, null);
            if ($type === 'toggle') {
                $this->lighting->{$property} = !$this->lighting->{$property};
                $this->onChange?->__invoke();
            } elseif ($type === 'reset') {
                $this->lighting->reset();
                $this->onChange?->__invoke();
            } elseif ($type === 'skyImage') {
                [$load, $clear] = $this->skyImageButtons($top);
                if (AnimationUi::hit($load, $x, $y)) {
                    ($this->editSkyImage)(false);
                } elseif ($this->lighting->skyImagePath !== null && AnimationUi::hit($clear, $x, $y)) {
                    ($this->editSkyImage)(true);
                }
            } elseif ($type === 'slider' && $y >= $top + 16) {
                [$left, $width] = $this->track();
                $this->slider = [$property, null, $row[3], $row[4], $left, $width, $row[5] ?? 0.0];
                $this->dragTo($x);
            } elseif ($type === 'color' && $y >= $top + 17) {
                foreach ([0, 1, 2] as $channel) {
                    [$left, $width] = $this->track($channel);
                    if ($x >= $left && $x <= $left + $width) {
                        $this->slider = [$property, $channel, 0.0, 1.0, $left, $width, 0.0];
                        $this->dragTo($x);
                        break;
                    }
                }
            }
            break;
        }
    }

    public function dragTo(float $x): void
    {
        if ($this->slider === null) {
            return;
        }
        [$property, $channel, $minimum, $maximum, $left, $width, $step] = $this->slider;
        $fraction = max(0.0, min(1.0, ($x - $left) / $width));
        $value = $minimum + ($maximum - $minimum) * $fraction;
        if ($step > 0.0) {
            $value = $minimum + round(($value - $minimum) / $step) * $step;
        }
        if ($channel === null) {
            if ($this->lighting->{$property} === $value) {
                return;
            }
            $this->lighting->{$property} = $value;
        } else {
            if ($this->lighting->{$property}[$channel] === $value) {
                return;
            }
            $this->lighting->{$property}[$channel] = $value;
        }
        $this->onChange?->__invoke();
    }

    public function stopDrag(): void
    {
        $this->slider = null;
    }

    public function draw(VGContext $context): void
    {
        $width = $this->windowWidth - $this->left;
        $bodyHeight = $this->windowHeight - $this->top;
        if ($bodyHeight <= 0) {
            return;
        }

        $context->save();
        $context->scissor($this->left + 1, $this->top, $width - 1, $bodyHeight);
        foreach ($this->rows() as [$rowTop, $rowHeight, $row]) {
            if ($rowTop + $rowHeight > $this->top && $rowTop < $this->windowHeight) {
                $this->drawRow($context, $rowTop, $row);
            }
        }
        $context->restore();

        if ($this->maxScroll() > 0.0) {
            $thumb = max(16, (int) ($bodyHeight * $bodyHeight / $this->contentHeight));
            $offset = (int) round(($bodyHeight - $thumb) * $this->scroll / $this->maxScroll());
            self::rect($context, $this->windowWidth - 4, $this->top + $offset,
                3, min($thumb, $bodyHeight), [82, 94, 114, 255], 1);
        }
    }

    private function drawRow(VGContext $context, int $top, array $row): void
    {
        [$type, $label] = $row;
        [$left, $width] = $this->track();
        $right = $left + $width;

        if ($type === 'section') {
            self::rect($context, $left, $top + 2, $width, 1, [57, 65, 81, 255]);
            Hud::drawBitmapText($context, $label, $left, $top + 8, 2, [145, 191, 255, 255]);
        } elseif ($type === 'skyImage') {
            [$load, $clear] = $this->skyImageButtons($top);
            $path = $this->lighting->skyImagePath;
            AnimationUi::button($context, $load, $path === null ? $label : basename($path));
            if ($path !== null) {
                AnimationUi::button($context, $clear, 'Clear');
            }
        } elseif ($type === 'toggle') {
            $on = $this->lighting->{$row[2]};
            Hud::drawBitmapText($context, $label, $left, $top + 9, 2);
            self::rect($context, $right - 38, $top + 4, 38, 20, $on ? [45, 100, 163, 255] : [63, 69, 82, 255], 4);
            Hud::drawBitmapText($context, $on ? 'On' : 'Off', $right - ($on ? 26 : 30), $top + 9, 2);
        } elseif ($type === 'slider') {
            [, , $property, $min, $max] = $row;
            $value = $this->lighting->{$property};
            $text = $property === 'azimuth' || $property === 'elevation'
                ? number_format($value, 0, '.', '') . ' DEG'
                : number_format($value, isset($row[5]) ? 0 : ($property === 'fogDensity' ? 3 : 2), '.', '');
            Hud::drawBitmapText($context, $label, $left, $top + 4, 2);
            Hud::drawBitmapText($context, $text, $right - (strlen($text) * 8 - 2), $top + 4, 2, [183, 197, 219, 255]);
            self::drawTrack($context, $left, $top + 21, $width, ($value - $min) / ($max - $min), [91, 157, 244, 255]);
        } elseif ($type === 'color') {
            $rgb = $this->lighting->{$row[2]};
            $bytes = array_map(static fn (float $value): int => (int) round($value * 255), $rgb);
            Hud::drawBitmapText($context, $label, $left, $top + 3, 2);
            self::rect($context, $right - 22, $top + 1, 22, 13, [...$bytes, 255], 3);
            foreach (['R', 'G', 'B'] as $channel => $name) {
                [$channelLeft, $channelWidth] = $this->track($channel);
                $color = self::CHANNEL_COLORS[$channel];
                Hud::drawBitmapText($context, $name . ' ' . $bytes[$channel], $channelLeft, $top + 18, 2, $color);
                self::drawTrack($context, $channelLeft, $top + 34, $channelWidth, $rgb[$channel], $color);
            }
        } else {
            self::rect($context, $left, $top + 4, $width, 27, [50, 58, 73, 255], 4);
            Hud::drawBitmapText($context, $label, $left + 10, $top + 12, 2);
        }
    }

    /** @return array{array{int, int, int, int}, array{int, int, int, int}} */
    private function skyImageButtons(int $top): array
    {
        [$left, $width] = $this->track();
        return [
            [$left, $top + 4, $this->lighting->skyImagePath === null ? $width : max(1, $width - 64), 26],
            [$left + $width - 58, $top + 4, 58, 26],
        ];
    }

    private static function drawTrack(VGContext $context, int $x, int $y, int $width, float $fraction, array $color): void
    {
        $filled = (int) round($width * max(0.0, min(1.0, $fraction)));
        self::rect($context, $x, $y, $width, 4, [61, 68, 84, 255], 2);
        if ($filled > 0) {
            self::rect($context, $x, $y, $filled, 4, $color, 2);
        }
        self::rect($context, $x + $filled - 2, $y - 2, 5, 8, $color, 2);
    }

    /** @return iterable<array{int, int, array}> */
    private function rows(): iterable
    {
        $y = $this->top + 8 - (int) round($this->scroll);
        foreach (self::ROWS as $row) {
            $height = self::ROW_HEIGHTS[$row[0]];
            yield [$y, $height, $row];
            $y += $height;
        }
    }

    private function maxScroll(): float
    {
        return max(0, $this->contentHeight - max(0, $this->windowHeight - $this->top));
    }

    /** @return array{int, int} */
    private function track(?int $channel = null): array
    {
        $left = $this->left + self::PADDING;
        $width = max(1, $this->windowWidth - $left - self::PADDING);
        if ($channel !== null) {
            $column = max(1, intdiv($width - 12, 3));
            return [$left + $channel * ($column + 6), $column];
        }

        return [$left, $width];
    }

    private static function rect(VGContext $context, int $x, int $y, int $width, int $height, array $color, int $radius = 0): void
    {
        $context->beginPath();
        $context->roundedRect($x, $y, $width, $height, $radius);
        $context->fillColori(...$color);
        $context->fill();
    }
}
