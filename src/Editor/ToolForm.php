<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Input;
use GL\VectorGraphics\VGContext;
use InvalidArgumentException;
use RuntimeException;

/** @internal A small editor form with editable fields and a result area. */
final class ToolForm
{
    private TextDialog|AnimationChoice|null $dialog = null;
    private string $result = '';
    private bool $failed = false;
    private int $first = 0;

    /**
     * @param array<string, array{string, string, string|array<string, string>}> $fields Label, value, and hint or choices.
     * @param Closure(array<string, string>): ?string $submit Return a result to keep the form open.
     */
    public function __construct(
        private readonly string $title,
        private array $fields,
        private readonly Closure $submit,
        private readonly string $submitLabel = 'Apply',
        private readonly bool $docked = false,
    ) {
    }

    public function update(Input $input, int $width, int $height): bool
    {
        if ($this->dialog !== null) {
            if ($this->dialog->update($input, $width, $height)) {
                $this->dialog = null;
            }
            return false;
        }
        if (!$input->isFocused()) {
            return false;
        }
        if ($input->wasPressed(GLFW_KEY_ESCAPE)) {
            return true;
        }
        $panel = $this->panel($width, $height);
        $this->first = max(0, min(count($this->fields) - $panel[3], $this->first - (int) round($input->scrollY())));
        foreach ($input->mousePresses(GLFW_MOUSE_BUTTON_LEFT) as [$x, $y]) {
            [$submit, $close] = $this->footer($panel);
            if (AnimationUi::hit($close, $x, $y)) {
                return true;
            }
            if (AnimationUi::hit($submit, $x, $y)) {
                try {
                    $values = array_map(static fn (array $field): string => $field[1], $this->fields);
                    $result = ($this->submit)($values);
                    $this->failed = false;
                    $this->result = $result ?? '';
                    return $result === null;
                } catch (InvalidArgumentException|RuntimeException $error) {
                    $this->failed = true;
                    $this->result = $error->getMessage();
                    return false;
                }
            }
            foreach ($this->rows($panel) as $key => $bounds) {
                if (AnimationUi::hit($bounds, $x, $y)) {
                    [$label, $value, $options] = $this->fields[$key];
                    $apply = function (string $value) use ($key): void {
                        $this->fields[$key][1] = $value;
                        $this->result = '';
                    };
                    $this->dialog = is_array($options) ? new AnimationChoice($label, $options, $apply, current: $value)
                        : new TextDialog($label, $options, 'Set', $apply, path: $value);
                    return false;
                }
            }
        }
        return false;
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        [$x, $y, $w, $rows] = $panel = $this->panel($width, $height);
        if (!$this->docked) {
            AnimationUi::rect($context, 0, 0, $width, $height, [3, 6, 11, 164]);
        }
        AnimationUi::rect($context, $x, $y, $w, 143 + $rows * 35, AnimationUi::PANEL, 6);
        AnimationUi::text($context, $this->title, $x + 14, $y + 19, $w - 28);
        foreach ($this->rows($panel) as $key => $bounds) {
            [$label, $value, $options] = $this->fields[$key];
            AnimationUi::button($context, $bounds, $label . ' / ' . (is_array($options) ? ($options[$value] ?? $value) : $value));
        }
        $at = $y + 53 + $rows * 35;
        foreach (array_slice(explode("\n", $this->result), 0, 3) as $line) {
            AnimationUi::text($context, $line, $x + 14, $at, $w - 28, $this->failed ? AnimationUi::WARM : AnimationUi::MUTED);
            $at += 16;
        }
        [$submit, $close] = $this->footer($panel);
        AnimationUi::button($context, $submit, $this->submitLabel, true);
        AnimationUi::button($context, $close, $this->docked ? 'Close' : 'Cancel');
        $this->dialog?->draw($context, $width, $height);
    }

    private function panel(int $width, int $height): array
    {
        $w = min(480, max(1, $width - 24));
        $rows = max(1, min(count($this->fields), intdiv(max(0, $height - 165), 35)));
        return [$this->docked ? max(0, $width - $w - 12) : intdiv($width - $w, 2),
            max(8, intdiv($height - 143 - $rows * 35, 2)), $w, $rows];
    }

    private function footer(array $panel): array
    {
        [$x, $y, $w, $rows] = $panel;
        $top = $y + 104 + $rows * 35;
        return [[$x + $w - 169, $top, 80, 27], [$x + $w - 83, $top, 69, 27]];
    }

    private function rows(array $panel): iterable
    {
        [$x, $y, $w, $rows] = $panel;
        $index = 0;
        foreach (array_keys(array_slice($this->fields, $this->first, $rows, true)) as $key) {
            yield $key => [$x + 14, $y + 38 + $index++ * 35, $w - 28, 29];
        }
    }
}
