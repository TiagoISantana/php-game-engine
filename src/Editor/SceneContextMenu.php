<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Input;
use GL\VectorGraphics\VGContext;

/** @internal Actions available at the scene tree pointer. */
final class SceneContextMenu
{
    private const ROW_HEIGHT = 28;

    /** @param array<string, Closure(): void> $actions */
    public function __construct(
        private readonly float $x,
        private readonly float $y,
        private readonly array $actions,
    ) {
    }

    public function update(Input $input, int $width, int $height): bool
    {
        if (!$input->isFocused()) {
            return true;
        }
        foreach ($input->events() as $event) {
            if (($event['key'] ?? null) === GLFW_KEY_ESCAPE) {
                return true;
            }
            if (!isset($event['button']) || $event['action'] !== GLFW_PRESS) {
                continue;
            }
            if ($event['button'] === GLFW_MOUSE_BUTTON_LEFT) {
                foreach ($this->rows($width, $height) as $label => $bounds) {
                    if (AnimationUi::hit($bounds, $event['x'], $event['y'])) {
                        ($this->actions[$label])();
                        break;
                    }
                }
            }
            return true;
        }
        return false;
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        [$x, $y, $w, $h] = $this->bounds($width, $height);
        AnimationUi::rect($context, $x, $y, $w, $h, AnimationUi::LINE, 5);
        AnimationUi::rect($context, $x + 1, $y + 1, $w - 2, $h - 2, AnimationUi::PANEL, 4);
        foreach ($this->rows($width, $height) as $label => $bounds) {
            AnimationUi::button($context, $bounds, $label);
        }
    }

    private function bounds(int $width, int $height): array
    {
        $w = min(206, max(1, $width - 8));
        $h = 8 + self::ROW_HEIGHT * count($this->actions);
        return [max(0, min((int) $this->x, $width - $w - 4)), max(0, min((int) $this->y, $height - $h - 4)), $w, $h];
    }

    private function rows(int $width, int $height): iterable
    {
        [$x, $y, $w] = $this->bounds($width, $height);
        $top = $y + 4;
        foreach (array_keys($this->actions) as $label) {
            yield $label => [$x + 4, $top, $w - 8, self::ROW_HEIGHT - 2];
            $top += self::ROW_HEIGHT;
        }
    }
}
