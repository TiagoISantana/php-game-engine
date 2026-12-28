<?php

declare(strict_types=1);

namespace GameEngine\UI;

use GL\VectorGraphics\VGContext;

final class Panel extends Control
{
    public function draw(VGContext $context, array $bounds, Theme $theme, bool $hovered, bool $pressed): void
    {
        $theme->box($context, $bounds, $theme->face);
    }
}
