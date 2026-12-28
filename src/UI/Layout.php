<?php

declare(strict_types=1);

namespace GameEngine\UI;

use InvalidArgumentException;

/** Positions a control inside the game viewport using normalized anchors and pixel offsets. */
final class Layout
{
    /** @param array{float, float, float, float} $anchors @param array{float, float, float, float} $offsets Left, top, right, bottom. */
    public function __construct(
        public readonly array $anchors = [0.0, 0.0, 0.0, 0.0],
        public readonly array $offsets = [0.0, 0.0, 120.0, 32.0],
    ) {
        foreach ([$anchors, $offsets] as $edges) {
            if (!array_is_list($edges) || count($edges) !== 4) {
                throw new InvalidArgumentException('A layout needs four anchors and four offsets.');
            }
            foreach ($edges as $value) {
                if ((!is_float($value) && !is_int($value)) || !is_finite($value)) {
                    throw new InvalidArgumentException('Layout coordinates must be finite numbers.');
                }
            }
        }
    }

    public static function at(float $x, float $y, float $width, float $height): self
    {
        return new self(offsets: [$x, $y, $x + $width, $y + $height]);
    }

    /** @return array{float, float, float, float} Left, top, width, height. */
    public function bounds(float $width, float $height): array
    {
        $left = $this->anchors[0] * $width + $this->offsets[0];
        $top = $this->anchors[1] * $height + $this->offsets[1];
        $right = $this->anchors[2] * $width + $this->offsets[2];
        $bottom = $this->anchors[3] * $height + $this->offsets[3];
        return [$left, $top, max(0.0, $right - $left), max(0.0, $bottom - $top)];
    }
}
