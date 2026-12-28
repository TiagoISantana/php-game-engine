<?php

declare(strict_types=1);

namespace GameEngine\UI;

use GL\VectorGraphics\VGContext;

class ProgressBar extends Control
{
    public function __construct(Layout $layout, public float $value = 0.0)
    {
        parent::__construct($layout);
    }

    public function draw(VGContext $context, array $bounds, Theme $theme, bool $hovered, bool $pressed): void
    {
        $theme->box($context, $bounds, $theme->face);
        $bounds[2] *= $this->fraction();
        $theme->box($context, $bounds, $this->enabled ? $theme->accent : $theme->muted);
    }

    protected function fraction(): float
    {
        return is_finite($this->value) ? max(0.0, min(1.0, $this->value)) : 0.0;
    }
}
