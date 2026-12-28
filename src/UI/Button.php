<?php

declare(strict_types=1);

namespace GameEngine\UI;

use Closure;
use GL\VectorGraphics\VGContext;

class Button extends Control
{
    private readonly Closure $action;

    /** @param callable(): void $action */
    public function __construct(Layout $layout, public string $text, callable $action)
    {
        parent::__construct($layout);
        $this->action = Closure::fromCallable($action);
    }

    public function interactive(): bool
    {
        return true;
    }

    public function pointerUp(array $bounds, float $x, float $y, bool $inside): void
    {
        if ($inside) {
            ($this->action)();
        }
    }

    public function draw(VGContext $context, array $bounds, Theme $theme, bool $hovered, bool $pressed): void
    {
        $theme->box($context, $bounds, $pressed ? $theme->accent : ($hovered ? $theme->hover : $theme->face));
        $theme->label($context, $bounds, $this->text, $this->enabled);
    }
}
