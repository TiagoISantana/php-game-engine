<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Input;
use GL\VectorGraphics\VGContext;
use RuntimeException;

/** @internal Confirms what to do with unsaved project changes before exiting. */
final class ExitDialog
{
    private const MIN_ROW_WIDTH = 274;
    private string $error = '';

    /** @param Closure(Input): void $save Saves and exits, or opens the project folder prompt. */
    public function __construct(private readonly Closure $save)
    {
    }

    public function update(Input $input, int $width, int $height): bool
    {
        if (!$input->isFocused()) {
            return false;
        }

        $buttons = $this->buttons(...$this->panel($width, $height));
        foreach ($input->events() as $event) {
            $key = $event['key'] ?? null;
            if ($key === GLFW_KEY_ESCAPE) {
                return true;
            }
            if ($key === GLFW_KEY_ENTER || $key === GLFW_KEY_KP_ENTER) {
                return $this->submitSave($input);
            }
            if (($event['button'] ?? null) !== GLFW_MOUSE_BUTTON_LEFT || $event['action'] !== GLFW_PRESS) {
                continue;
            }
            foreach ($buttons as $label => $bounds) {
                if (!AnimationUi::hit($bounds, $event['x'], $event['y'])) {
                    continue;
                }
                if ($label === 'Save') {
                    return $this->submitSave($input);
                }
                if ($label === "Don't Save") {
                    $input->requestClose();
                }
                return true;
            }
        }

        return false;
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        [$left, $top, $panelWidth, $panelHeight] = $panel = $this->panel($width, $height);
        AnimationUi::rect($context, 0, 0, $width, $height, [3, 6, 11, 164]);
        AnimationUi::rect($context, $left, $top, $panelWidth, $panelHeight, AnimationUi::PANEL, 6);
        AnimationUi::text($context, 'Save changes before exiting?', $left + 14, $top + 20, $panelWidth - 28);
        if ($this->error !== '') {
            AnimationUi::text($context, $this->error, $left + 14, $top + 48, $panelWidth - 28, AnimationUi::WARM);
        }
        foreach ($this->buttons(...$panel) as $label => $bounds) {
            AnimationUi::button($context, $bounds, $label, active: $label === 'Save');
        }
    }

    private function submitSave(Input $input): bool
    {
        try {
            ($this->save)($input);
            return true;
        } catch (RuntimeException $exception) {
            $this->error = $exception->getMessage();
            return false;
        }
    }

    /** @return array{int, int, int, int} */
    private function panel(int $width, int $height): array
    {
        $panelWidth = min(500, max(1, $width - 24));
        $panelHeight = $panelWidth < self::MIN_ROW_WIDTH ? 200 : 128;
        return [intdiv($width - $panelWidth, 2), max(0, intdiv($height - $panelHeight, 2)), $panelWidth, $panelHeight];
    }

    /** @return array<string, array{int, int, int, int}> */
    private function buttons(int $left, int $top, int $width, int $height): array
    {
        $bottomRow = $top + $height - 42;
        if ($width < self::MIN_ROW_WIDTH) {
            return [
                'Save' => [$left + 12, $bottomRow - 72, $width - 24, 30],
                "Don't Save" => [$left + 12, $bottomRow - 36, $width - 24, 30],
                'Cancel' => [$left + 12, $bottomRow, $width - 24, 30],
            ];
        }

        return [
            'Cancel' => [$left + 12, $bottomRow, 74, 30],
            "Don't Save" => [$left + $width - 180, $bottomRow, 96, 30],
            'Save' => [$left + $width - 76, $bottomRow, 64, 30],
        ];
    }
}
