<?php

declare(strict_types=1);

namespace GameEngine\UI;

use GL\VectorGraphics\VGContext;

final class CheckBox extends Button
{
    /** @param callable(bool): void $changed */
    public function __construct(Layout $layout, string $text, callable $changed, public bool $checked = false)
    {
        parent::__construct($layout, $text, function () use ($changed): void {
            $this->checked = !$this->checked;
            $changed($this->checked);
        });
    }

    public function draw(VGContext $context, array $bounds, Theme $theme, bool $hovered, bool $pressed): void
    {
        [$x, $y, $width, $height] = $bounds;
        $size = min(16.0, $height, $width);
        $theme->box($context, [$x, $y + ($height - $size) * 0.5, $size, $size], $this->checked ? $theme->accent : $theme->face);
        $theme->label($context, [$x + $size, $y, $width - $size, $height], $this->text, $this->enabled);
    }
}
