<?php

declare(strict_types=1);

namespace GameEngine\UI;

use Closure;
use GL\VectorGraphics\VGContext;

final class Slider extends ProgressBar
{
    private readonly Closure $changed;

    /** @param callable(float): void $changed */
    public function __construct(Layout $layout, callable $changed, float $value = 0.0)
    {
        parent::__construct($layout, $value);
        $this->changed = Closure::fromCallable($changed);
    }

    public function interactive(): bool
    {
        return true;
    }

    public function pointerDown(array $bounds, float $x, float $y): void
    {
        $this->setFromPointer($bounds, $x);
    }

    public function pointerMove(array $bounds, float $x, float $y): void
    {
        $this->setFromPointer($bounds, $x);
    }

    public function pointerUp(array $bounds, float $x, float $y, bool $inside): void
    {
        $this->setFromPointer($bounds, $x);
    }

    private function setFromPointer(array $bounds, float $x): void
    {
        if ($bounds[2] > 0.0) {
            $next = max(0.0, min(1.0, ($x - $bounds[0]) / $bounds[2]));
            if ($next !== $this->value) {
                $this->value = $next;
                ($this->changed)($next);
            }
        }
    }

    public function draw(VGContext $context, array $bounds, Theme $theme, bool $hovered, bool $pressed): void
    {
        [$x, $y, $width, $height] = $bounds;
        $center = $y + $height * 0.5;
        parent::draw($context, [$x, $center - 2.0, $width, 4.0], $theme, $hovered, $pressed);
        $context->beginPath();
        $context->circle($x + $width * $this->fraction(), $center, min(6.0, $height * 0.5));
        $context->fillColori(...($hovered || $pressed ? $theme->accent : $theme->text));
        $context->fill();
    }
}
