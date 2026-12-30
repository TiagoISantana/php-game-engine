<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use Closure;
use GameEngine\Scene\Camera;
use GameEngine\Scene\Entity;
use GL\Math\Vec3;
use GL\VectorGraphics\VGContext;

/** @internal Screen-space FPS and status text. */
final class Hud
{
    // Each row is a three-pixel bitmask in the bitmap font.
    private const GLYPHS = [
        '0' => [0b111, 0b101, 0b101, 0b101, 0b111],
        '1' => [0b010, 0b110, 0b010, 0b010, 0b111],
        '2' => [0b111, 0b001, 0b111, 0b100, 0b111],
        '3' => [0b111, 0b001, 0b111, 0b001, 0b111],
        '4' => [0b101, 0b101, 0b111, 0b001, 0b001],
        '5' => [0b111, 0b100, 0b111, 0b001, 0b111],
        '6' => [0b111, 0b100, 0b111, 0b101, 0b111],
        '7' => [0b111, 0b001, 0b010, 0b010, 0b010],
        '8' => [0b111, 0b101, 0b111, 0b101, 0b111],
        '9' => [0b111, 0b101, 0b111, 0b001, 0b111],
        '-' => [0b000, 0b000, 0b111, 0b000, 0b000],
        '+' => [0b000, 0b010, 0b111, 0b010, 0b000],
        '%' => [0b101, 0b001, 0b010, 0b100, 0b101],
        '_' => [0b000, 0b000, 0b000, 0b000, 0b111],
        '.' => [0b000, 0b000, 0b000, 0b000, 0b010],
        "'" => [0b010, 0b010, 0b000, 0b000, 0b000],
        ',' => [0b000, 0b000, 0b000, 0b010, 0b100],
        '/' => [0b001, 0b001, 0b010, 0b100, 0b100],
        '\\' => [0b100, 0b100, 0b010, 0b001, 0b001],
        ':' => [0b000, 0b010, 0b000, 0b010, 0b000],
        '~' => [0b000, 0b000, 0b011, 0b110, 0b000],
        '?' => [0b111, 0b001, 0b011, 0b000, 0b010],
        ' ' => [],
        'A' => [0b010, 0b101, 0b111, 0b101, 0b101],
        'B' => [0b110, 0b101, 0b110, 0b101, 0b110],
        'C' => [0b111, 0b100, 0b100, 0b100, 0b111],
        'D' => [0b110, 0b101, 0b101, 0b101, 0b110],
        'E' => [0b111, 0b100, 0b110, 0b100, 0b111],
        'F' => [0b111, 0b100, 0b110, 0b100, 0b100],
        'G' => [0b111, 0b100, 0b101, 0b101, 0b111],
        'H' => [0b101, 0b101, 0b111, 0b101, 0b101],
        'I' => [0b111, 0b010, 0b010, 0b010, 0b111],
        'J' => [0b011, 0b001, 0b001, 0b101, 0b111],
        'K' => [0b101, 0b101, 0b110, 0b101, 0b101],
        'L' => [0b100, 0b100, 0b100, 0b100, 0b111],
        'M' => [0b101, 0b111, 0b111, 0b101, 0b101],
        'N' => [0b101, 0b111, 0b111, 0b111, 0b101],
        'O' => [0b010, 0b101, 0b101, 0b101, 0b010],
        'P' => [0b111, 0b101, 0b111, 0b100, 0b100],
        'Q' => [0b111, 0b101, 0b101, 0b111, 0b001],
        'R' => [0b110, 0b101, 0b110, 0b101, 0b101],
        'S' => [0b111, 0b100, 0b111, 0b001, 0b111],
        'T' => [0b111, 0b010, 0b010, 0b010, 0b010],
        'U' => [0b101, 0b101, 0b101, 0b101, 0b111],
        'V' => [0b101, 0b101, 0b101, 0b101, 0b010],
        'W' => [0b101, 0b101, 0b111, 0b111, 0b101],
        'X' => [0b101, 0b101, 0b010, 0b101, 0b101],
        'Y' => [0b101, 0b101, 0b010, 0b010, 0b010],
        'Z' => [0b111, 0b001, 0b010, 0b100, 0b111],
    ];

    private const PIXEL_SIZE = 3;
    private const PADDING = 6;
    private const MARGIN = 12;
    private const LINE_GAP = 4;
    private static ?Closure $textRenderer = null;

    private VGContext $context;

    public function __construct()
    {
        $this->context = new VGContext();
    }

    public function draw(
        string $fps,
        string $status,
        int $width,
        int $height,
        float $pixelRatio,
        ?callable $drawOverlay = null,
        ?RenderingBackend $backend = null,
        ?string $fallbackReason = null,
    ): void {
        $this->context->beginFrame($width, $height, $pixelRatio);
        if ($drawOverlay !== null) {
            $this->context->save();
            $drawOverlay($this->context, $width, $height);
            $this->context->restore();
        }
        if ($fps !== '') {
            $this->drawFps($fps, $width, $height, $backend, $fallbackReason);
        }
        if ($status !== '') {
            self::drawCornerPanel($this->context, [$status], $width, $height, self::PIXEL_SIZE, right: false, bottom: true);
        }
        $this->context->endFrame();
    }

    private function drawFps(string $fps, int $width, int $height, ?RenderingBackend $backend, ?string $fallbackReason): void
    {
        $pixelSize = $backend === null ? self::PIXEL_SIZE : 2;
        $label = $backend === null ? $fps : $fps . ' / ' . $backend->label();
        self::drawCornerPanel($this->context, [$label], $width, $height, $pixelSize, right: true, bottom: false);
        if ($fallbackReason !== null) {
            $reason = trim(preg_replace('/\s+/', ' ', $fallbackReason) ?? $fallbackReason);
            $lines = self::noticeLines($reason, min($width, 424), $pixelSize);
            if (count($lines) > 4) {
                $lines = array_slice($lines, 0, 4);
                $lines[3] = rtrim(substr($lines[3], 0, -3)) . '...';
            }
            $offset = 5 * $pixelSize + 2 * self::PADDING + self::LINE_GAP;
            self::drawCornerPanel($this->context, $lines, $width, $height, $pixelSize, right: true, bottom: false, topOffset: $offset);
        }
    }

    public static function drawSelectedTransform(VGContext $context, Entity $entity, int $width, int $height): void
    {
        $groups = [
            'WORLD POSITION' => self::formatAxes($entity->worldPosition()),
            ($entity->parent() === null ? 'ROTATION DEG' : 'LOCAL ROTATION DEG') => self::formatAxes($entity->rotation, rad2deg(1.0)),
        ];
        if (!$entity instanceof Camera) {
            $groups[$entity->parent() === null ? 'SCALE' : 'LOCAL SCALE'] = self::formatAxes($entity->scale);
        }
        $pixelSize = 2;
        $availableWidth = $width - 2 * self::MARGIN;
        $labelLength = max(array_map('strlen', array_keys($groups))) + 2;
        $lines = [];
        foreach ($groups as $label => $axes) {
            $lines[] = str_pad($label, $labelLength) . implode('  ', $axes);
        }

        if (self::panelWidth($lines, $pixelSize) > $availableWidth) {
            $lines = [];
            foreach ($groups as $label => $axes) {
                $lines[] = $label;
                $values = implode('  ', $axes);
                if (self::labelWidth($values, $pixelSize) <= $availableWidth) {
                    $lines[] = $values;
                } else {
                    array_push($lines, ...$axes);
                }
            }
        }

        self::drawCornerPanel($context, $lines, $width, $height, $pixelSize, right: true, bottom: true);
    }

    public static function drawEditorNotice(VGContext $context, string $notice, int $width, int $top): void
    {
        $pixelSize = 2;
        self::drawCornerPanel($context, self::noticeLines($notice, $width, $pixelSize), $width, 0, $pixelSize,
            right: false, bottom: false, topOffset: $top);
    }

    /** @return non-empty-list<string> */
    private static function noticeLines(string $notice, int $width, int $pixelSize): array
    {
        $characters = max(1, intdiv($width - 2 * (self::MARGIN + self::PADDING) + $pixelSize, 4 * $pixelSize));
        return explode("\n", wordwrap($notice, $characters, "\n", true));
    }

    /** @param array{int, int, int, int} $color */
    public static function drawCameraIcon(VGContext $context, float $x, float $y, float $size, array $color): void
    {
        $context->beginPath();
        $context->roundedRect($x - $size, $y - $size * 0.58, $size * 1.3, $size * 1.16, 2);
        $context->moveTo($x + $size * 0.3, $y - $size * 0.22);
        $context->lineTo($x + $size, $y - $size * 0.58);
        $context->lineTo($x + $size, $y + $size * 0.58);
        $context->lineTo($x + $size * 0.3, $y + $size * 0.22);
        $context->strokeWidth(1.5);
        $context->strokeColori(...$color);
        $context->stroke();
    }

    /** @return list<string> */
    private static function formatAxes(Vec3 $vector, float $factor = 1.0): array
    {
        return [
            'X ' . number_format($vector->x * $factor, 2, '.', ''),
            'Y ' . number_format($vector->y * $factor, 2, '.', ''),
            'Z ' . number_format($vector->z * $factor, 2, '.', ''),
        ];
    }

    private static function labelWidth(string $label, int $pixelSize): int
    {
        return strlen($label) * 4 * $pixelSize - $pixelSize + 2 * self::PADDING;
    }

    /** @param non-empty-list<string> $lines */
    private static function panelWidth(array $lines, int $pixelSize): int
    {
        return max(array_map(static fn (string $line): int => self::labelWidth($line, $pixelSize), $lines));
    }

    /** @param non-empty-list<string> $lines */
    private static function drawCornerPanel(
        VGContext $context,
        array $lines,
        int $width,
        int $height,
        int $pixelSize,
        bool $right,
        bool $bottom,
        int $topOffset = 0,
    ): void {
        $panelWidth = self::panelWidth($lines, $pixelSize);
        $lineHeight = 5 * $pixelSize;
        $panelHeight = count($lines) * ($lineHeight + self::LINE_GAP) - self::LINE_GAP + 2 * self::PADDING;
        $left = $right ? $width - self::MARGIN - $panelWidth : self::MARGIN;
        $top = $bottom ? $height - self::MARGIN - $panelHeight : self::MARGIN + $topOffset;

        $context->beginPath();
        $context->rect($left, $top, $panelWidth, $panelHeight);
        $context->fillColori(9, 13, 20, 220);
        $context->fill();

        $textTop = $top + self::PADDING;
        foreach ($lines as $line) {
            self::drawBitmapText($context, $line, $left + self::PADDING, $textTop, $pixelSize);
            $textTop += $lineHeight + self::LINE_GAP;
        }
    }

    /** @param (Closure(VGContext, string, int, int, int, array): bool)|null $renderer */
    public static function withTextRenderer(?Closure $renderer, Closure $draw): void
    {
        $previous = self::$textRenderer;
        self::$textRenderer = $renderer;
        try {
            $draw();
        } finally {
            self::$textRenderer = $previous;
        }
    }

    public static function drawCustomText(VGContext $context, string $label, int $left, int $top, int $pixelSize, array $color): bool
    {
        return self::$textRenderer !== null && (self::$textRenderer)($context, $label, $left, $top, $pixelSize, $color);
    }

    /** @param array{int, int, int, int} $color */
    public static function drawBitmapText(
        VGContext $context,
        string $label,
        int $left,
        int $top,
        int $pixelSize,
        array $color = [235, 242, 255, 255],
    ): void {
        if (self::drawCustomText($context, $label, $left, $top, $pixelSize, $color)) {
            return;
        }
        $characterAdvance = 4 * $pixelSize;
        $context->beginPath();
        foreach (str_split(strtoupper($label)) as $index => $character) {
            foreach (self::GLYPHS[$character] ?? self::GLYPHS['?'] as $row => $pixels) {
                for ($column = 0; $column < 3; ++$column) {
                    if ($pixels & (0b100 >> $column)) {
                        $x = $left + $index * $characterAdvance + $column * $pixelSize;
                        $y = $top + $row * $pixelSize;
                        $context->rect($x, $y, $pixelSize, $pixelSize);
                    }
                }
            }
        }
        $context->fillColori(...$color);
        $context->fill();
    }
}
