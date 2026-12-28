<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Input;
use GL\VectorGraphics\VGContext;
use RuntimeException;

/** @internal Searchable list for clips, tracks, and animation targets. */
final class AnimationChoice
{
    private const ROW = 28;
    private string $query = '';
    private string $error = '';
    private int $first = 0;
    private int $selected = 0;

    /** @param array<string|int, string> $labels @param Closure(string): void $choose */
    public function __construct(private readonly string $title, private readonly array $labels, private readonly Closure $choose)
    {
    }

    public function update(Input $input, int $width, int $height): bool
    {
        if (!$input->isFocused()) {
            return false;
        }
        [$left, $top, $panelWidth, $rows] = $this->panel($width, $height);
        $options = $this->options();
        $this->first = max(0, min($this->first - (int) round($input->scrollY() * 3), count($options) - $rows));
        foreach ($input->events() as $event) {
            if (isset($event['text'])) {
                $this->query .= $event['text'];
                $options = $this->resetList();
                continue;
            }
            if (isset($event['key'])) {
                switch ($event['key']) {
                    case GLFW_KEY_ESCAPE:
                        return true;
                    case GLFW_KEY_ENTER:
                    case GLFW_KEY_KP_ENTER:
                        return $this->submit($options, $this->selected);
                    case GLFW_KEY_UP:
                    case GLFW_KEY_DOWN:
                        $this->selected = max(0, min(count($options) - 1, $this->selected + ($event['key'] === GLFW_KEY_UP ? -1 : 1)));
                        $this->first = min($this->selected, max($this->first, $this->selected - $rows + 1));
                        break;
                    case GLFW_KEY_BACKSPACE:
                        $this->query = preg_replace('/.$/us', '', $this->query) ?? '';
                        $options = $this->resetList();
                        break;
                }
                continue;
            }
            if (($event['button'] ?? null) !== GLFW_MOUSE_BUTTON_LEFT || $event['action'] !== GLFW_PRESS) {
                continue;
            }
            $x = $event['x'];
            $y = $event['y'];
            if (AnimationUi::hit([$left + $panelWidth - 92, $top + 10, 80, 26], $x, $y)) {
                return true;
            }
            if (AnimationUi::hit([$left + 12, $top + 76, $panelWidth - 24, $rows * self::ROW], $x, $y)) {
                return $this->submit($options, $this->first + (int) floor(($y - $top - 76) / self::ROW));
            }
        }
        return false;
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        [$left, $top, $panelWidth, $rows] = $this->panel($width, $height);
        AnimationUi::rect($context, 0, 0, $width, $height, [3, 6, 11, 164]);
        AnimationUi::rect($context, $left, $top, $panelWidth, 108 + $rows * self::ROW, AnimationUi::PANEL, 6);
        AnimationUi::text($context, $this->title, $left + 14, $top + 18, $panelWidth - 112);
        AnimationUi::button($context, [$left + $panelWidth - 92, $top + 10, 80, 26], 'Cancel');
        AnimationUi::rect($context, $left + 12, $top + 42, $panelWidth - 24, 26, AnimationUi::BODY, 4);
        $search = $this->query === '' ? 'Type to filter' : $this->query;
        AnimationUi::text($context, $search, $left + 20, $top + 50, $panelWidth - 40, AnimationUi::MUTED);
        $options = $this->options();
        if ($options === []) {
            AnimationUi::text($context, 'No matches', $left + 20, $top + 85, $panelWidth - 40, AnimationUi::MUTED);
        }
        for ($row = 0; $row < $rows; ++$row) {
            $index = $this->first + $row;
            if (!isset($options[$index])) {
                break;
            }
            AnimationUi::button($context, [$left + 12, $top + 76 + $row * self::ROW, $panelWidth - 24, self::ROW - 2],
                $this->labels[$options[$index]], $index === $this->selected);
        }
        if ($this->error !== '') {
            AnimationUi::text($context, $this->error, $left + 14, $top + 86 + $rows * self::ROW, $panelWidth - 28, AnimationUi::WARM);
        }
    }

    /** @return list<string|int> */
    private function options(): array
    {
        return array_keys(array_filter($this->labels, fn (string $label): bool => stripos($label, $this->query) !== false));
    }

    private function resetList(): array
    {
        $this->first = $this->selected = 0;
        $this->error = '';
        return $this->options();
    }

    private function submit(array $options, int $index): bool
    {
        if (!isset($options[$index])) {
            return false;
        }
        try {
            ($this->choose)((string) $options[$index]);
            return true;
        } catch (RuntimeException $exception) {
            $this->error = $exception->getMessage();
            return false;
        }
    }

    /** @return array{int, int, int, int} */
    private function panel(int $width, int $height): array
    {
        $w = min(600, max(20, $width - 24));
        $rows = max(1, min(12, count($this->labels), intdiv(max(0, $height - 132), self::ROW)));
        return [intdiv($width - $w, 2), max(0, intdiv($height - 108 - $rows * self::ROW, 2)), $w, $rows];
    }
}
