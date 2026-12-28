<?php

declare(strict_types=1);

namespace GameEngine\UI;

use GL\VectorGraphics\VGContext;

abstract class Control
{
    public bool $visible = true;
    public bool $enabled = true;

    public function __construct(public Layout $layout)
    {
    }

    public function interactive(): bool
    {
        return false;
    }

    public function pointerDown(array $bounds, float $x, float $y): void
    {
    }

    public function pointerMove(array $bounds, float $x, float $y): void
    {
    }

    public function pointerUp(array $bounds, float $x, float $y, bool $inside): void
    {
    }

    abstract public function draw(VGContext $context, array $bounds, Theme $theme, bool $hovered, bool $pressed): void;
}
