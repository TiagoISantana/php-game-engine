<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Input;
use GL\VectorGraphics\VGContext;
use RuntimeException;

/** @internal Searchable picker for actions and settings. */
final class AnimationChoice
{
    private const ROW = 28;
    private string $query = '';
    private string $error = '';
    private int $first = 0;
    private ?string $selected;
    private readonly ?string $current;
    private int $visibleRows = 0;

    /** @param array<string|int, string> $labels @param Closure(string): void $choose */
    public function __construct(
        private readonly string $title,
        private readonly array $labels,
        private readonly Closure $choose,
        string|int|null $current = null,
        private readonly bool $confirm = false,
    ) {
        $this->current = $current !== null && array_key_exists($current, $labels) ? (string) $current : null;
        $first = array_key_first($labels);
        $this->selected = $this->current ?? ($first === null ? null : (string) $first);
    }

    public function update(Input $input, int $width, int $height): bool
    {
        if (!$input->isFocused()) {
            return false;
        }
        [$left, $top, $panelWidth, $rows] = $this->panel($width, $height);
        $options = $this->visibleOptions($rows);
        $this->first = max(0, min($this->first - (int) round($input->scrollY() * 3), count($options) - $rows));
        foreach ($input->events() as $event) {
            if (isset($event['text'])) {
                $this->query .= $event['text'];
                $options = $this->resetList($rows);
                continue;
            }
            if (isset($event['key'])) {
                switch ($event['key']) {
                    case GLFW_KEY_ESCAPE:
                        return true;
                    case GLFW_KEY_ENTER:
                    case GLFW_KEY_KP_ENTER:
                        return $this->submit($options, $this->selectedIndex($options));
                    case GLFW_KEY_UP:
                    case GLFW_KEY_DOWN:
                        if ($options !== []) {
                            $index = max(0, min(count($options) - 1, $this->selectedIndex($options) + ($event['key'] === GLFW_KEY_UP ? -1 : 1)));
                            $this->select($options[$index]);
                            $this->reveal($index, $rows);
                        }
                        break;
                    case GLFW_KEY_BACKSPACE:
                        $this->query = preg_replace('/.$/us', '', $this->query) ?? '';
                        $options = $this->resetList($rows);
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
            if ($this->confirm && AnimationUi::hit($this->applyButton($left, $top, $panelWidth, $rows), $x, $y)) {
                return $this->submit($options, $this->selectedIndex($options));
            }
            if (AnimationUi::hit([$left + 12, $top + 76, $panelWidth - 24, $rows * self::ROW], $x, $y)) {
                $index = $this->first + (int) floor(($y - $top - 76) / self::ROW);
                if (isset($options[$index])) {
                    if (!$this->confirm) {
                        return $this->submit($options, $index);
                    }
                    $this->select($options[$index]);
                }
            }
        }
        return false;
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        [$left, $top, $panelWidth, $rows] = $this->panel($width, $height);
        AnimationUi::rect($context, 0, 0, $width, $height, [3, 6, 11, 164]);
        AnimationUi::rect($context, $left, $top, $panelWidth, $this->panelHeight($rows), AnimationUi::PANEL, 6);
        AnimationUi::text($context, $this->title, $left + 14, $top + 18, $panelWidth - 112);
        AnimationUi::button($context, [$left + $panelWidth - 92, $top + 10, 80, 26], 'Cancel');
        AnimationUi::rect($context, $left + 12, $top + 42, $panelWidth - 24, 26, AnimationUi::BODY, 4);
        $search = $this->query === '' ? 'Type to filter' : $this->query;
        AnimationUi::text($context, $search, $left + 20, $top + 50, $panelWidth - 40, AnimationUi::MUTED);
        $options = $this->visibleOptions($rows);
        $selected = $this->selectedIndex($options);
        if ($options === []) {
            AnimationUi::text($context, 'No matches', $left + 20, $top + 85, $panelWidth - 40, AnimationUi::MUTED);
        }
        for ($row = 0; $row < $rows; ++$row) {
            $index = $this->first + $row;
            if (!isset($options[$index])) {
                break;
            }
            $key = $options[$index];
            $label = $this->labels[$key] . ((string) $key === $this->current ? ' / Current' : '');
            AnimationUi::button($context, [$left + 12, $top + 76 + $row * self::ROW, $panelWidth - 24, self::ROW - 2],
                $label, $index === $selected);
        }
        if ($this->error !== '') {
            AnimationUi::text($context, $this->error, $left + 14, $top + 86 + $rows * self::ROW, $panelWidth - 28, AnimationUi::WARM);
        }
        if ($this->confirm) {
            AnimationUi::button($context, $this->applyButton($left, $top, $panelWidth, $rows), 'Apply',
                active: $options !== [], enabled: $options !== []);
        }
    }

    /** @return list<string|int> */
    private function options(): array
    {
        return array_keys(array_filter($this->labels, fn (string $label): bool => stripos($label, $this->query) !== false));
    }

    /** @param list<string|int> $options */
    private function selectedIndex(array $options): int
    {
        foreach ($options as $index => $key) {
            if ((string) $key === $this->selected) {
                return $index;
            }
        }
        return 0;
    }

    private function select(string|int $key): void
    {
        $this->selected = (string) $key;
        $this->error = '';
    }

    private function reveal(int $index, int $rows): void
    {
        $this->first = min($index, max($this->first, $index - $rows + 1));
    }

    private function visibleOptions(int $rows): array
    {
        $options = $this->options();
        $this->first = min($this->first, max(0, count($options) - $rows));
        if ($this->visibleRows !== $rows) {
            $this->visibleRows = $rows;
            $this->reveal($this->selectedIndex($options), $rows);
        }
        return $options;
    }

    private function resetList(int $rows): array
    {
        $this->first = 0;
        $this->error = '';
        $options = $this->options();
        $this->reveal($this->selectedIndex($options), $rows);
        return $options;
    }

    private function submit(array $options, int $index): bool
    {
        if (!isset($options[$index])) {
            return false;
        }
        $this->select($options[$index]);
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
        $rows = max(1, min(12, count($this->labels), intdiv(max(0, $height - $this->panelHeight(0) - 24), self::ROW)));
        return [intdiv($width - $w, 2), max(0, intdiv($height - $this->panelHeight($rows), 2)), $w, $rows];
    }

    private function panelHeight(int $rows): int
    {
        return 108 + $rows * self::ROW + ($this->confirm ? 34 : 0);
    }

    private function applyButton(int $left, int $top, int $width, int $rows): array
    {
        return [$left + $width - 92, $top + $this->panelHeight($rows) - 36, 80, 26];
    }
}
