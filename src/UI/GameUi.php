<?php

declare(strict_types=1);

namespace GameEngine\UI;

use GameEngine\Input;
use GL\VectorGraphics\VGContext;

/** A game overlay with ordered controls and pointer capture. */
final class GameUi
{
    /** @var array<int, Control> */
    private array $controls = [];
    private ?Control $hovered = null;
    private ?Control $pressed = null;
    private bool $consumed = false;

    public function __construct(public Theme $theme = new Theme())
    {
    }

    /** @template T of Control @param T $control @return T */
    public function add(Control $control): Control
    {
        $this->controls[spl_object_id($control)] = $control;
        return $control;
    }

    public function remove(Control $control): void
    {
        unset($this->controls[spl_object_id($control)]);
        if ($this->pressed === $control) {
            $this->pressed = null;
        }
        if ($this->hovered === $control) {
            $this->hovered = null;
        }
    }

    public function clear(): void
    {
        $this->controls = [];
        $this->hovered = $this->pressed = null;
    }

    public function capturesPointer(): bool
    {
        return $this->consumed || $this->hovered !== null || $this->pressed !== null;
    }

    /** @internal @param list<Control> $sceneControls */
    public function update(Input $input, array $sceneControls = []): void
    {
        $this->consumed = false;
        $controls = [...$sceneControls, ...array_values($this->controls)];
        if ($controls === [] || !$input->isFocused() || $input->isMouseCaptured()) {
            $this->hovered = $this->pressed = null;
            return;
        }
        if ($this->pressed !== null && !in_array($this->pressed, $controls, true)) {
            $this->pressed = null;
        }

        [$width, $height] = $input->viewportSize();
        foreach ($input->mouseEvents(GLFW_MOUSE_BUTTON_LEFT) as [$action, $x, $y]) {
            if ($action === GLFW_PRESS) {
                $control = $this->pressed = $this->hit($sceneControls, $x, $y, $width, $height);
                if ($control !== null) {
                    $this->consumed = true;
                    $control->pointerDown($control->layout->bounds($width, $height), $x, $y);
                }
            } elseif ($action === GLFW_RELEASE) {
                $control = $this->pressed;
                $this->pressed = null;
                if ($control !== null && self::interactive($control)) {
                    $this->consumed = true;
                    $control->pointerUp($control->layout->bounds($width, $height), $x, $y,
                        $control === $this->hit($sceneControls, $x, $y, $width, $height));
                }
            }
        }
        [$x, $y] = $input->cursorPosition();
        if ($this->pressed !== null) {
            $control = $this->pressed;
            if ($input->isMouseDown(GLFW_MOUSE_BUTTON_LEFT) && self::interactive($control)) {
                $control->pointerMove($control->layout->bounds($width, $height), $x, $y);
            } else {
                $this->pressed = null;
            }
        }
        $this->hovered = $this->hit($sceneControls, $x, $y, $width, $height);
    }

    /** @internal @param list<Control> $sceneControls */
    public function draw(VGContext $context, int $width, int $height, array $sceneControls = [], ?Theme $sceneTheme = null): void
    {
        $controls = [...array_values($sceneControls), ...array_values($this->controls)];
        if ($controls === []) {
            return;
        }
        $context->save();
        $context->scissor(0, 0, $width, $height);
        $sceneCount = count($sceneControls);
        foreach ($controls as $index => $control) {
            if (!$control->visible) {
                continue;
            }
            $bounds = $control->layout->bounds($width, $height);
            if ($bounds[2] > 0.0 && $bounds[3] > 0.0) {
                $context->save();
                $theme = $index < $sceneCount ? ($sceneTheme ?? $this->theme) : $this->theme;
                $control->draw($context, $bounds, $theme, $control === $this->hovered, $control === $this->pressed);
                $context->restore();
            }
        }
        $context->restore();
    }

    /** @param list<Control> $sceneControls */
    private function hit(array $sceneControls, float $x, float $y, int $width, int $height): ?Control
    {
        if ($x < 0 || $y < 0 || $x >= $width || $y >= $height) {
            return null;
        }
        foreach (array_reverse([...$sceneControls, ...array_values($this->controls)]) as $control) {
            if (!self::interactive($control)) {
                continue;
            }
            [$left, $top, $w, $h] = $control->layout->bounds($width, $height);
            if ($x >= $left && $x < $left + $w && $y >= $top && $y < $top + $h) {
                return $control;
            }
        }
        return null;
    }

    private static function interactive(Control $control): bool
    {
        return $control->visible && $control->enabled && $control->interactive();
    }
}
