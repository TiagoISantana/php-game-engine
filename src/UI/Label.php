<?php

declare(strict_types=1);

namespace GameEngine\UI;

use GL\VectorGraphics\VGContext;

final class Label extends Control
{
    public function __construct(Layout $layout, public string $text = '')
    {
        parent::__construct($layout);
    }

    public function draw(VGContext $context, array $bounds, Theme $theme, bool $hovered, bool $pressed): void
    {
        $theme->label($context, $bounds, $this->text, $this->enabled);
    }
}
