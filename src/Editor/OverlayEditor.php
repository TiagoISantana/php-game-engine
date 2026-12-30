<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Input;
use GameEngine\Rendering\Hud;
use GameEngine\Rendering\ViewportBounds;
use GameEngine\Rendering\ViewportProjection;
use GameEngine\Scene\CanvasLayer;
use GameEngine\Scene\Scene;
use GameEngine\UI\GameUi;
use GameEngine\UI\Layout;
use GameEngine\UI\OverlayWidget;
use GL\VectorGraphics\VGContext;
use InvalidArgumentException;
use RuntimeException;

/** @internal Visual workspace for a single screen-space CanvasLayer. */
final class OverlayEditor
{
    private const HEADER = 48;
    private const ROW = 28;
    private const LIST_TOP = 154;
    private const ANCHORS = [
        'Top Left' => [0, 0, 0, 0], 'Top Right' => [1, 0, 1, 0],
        'Center' => [0.5, 0.5, 0.5, 0.5], 'Bottom Left' => [0, 1, 0, 1],
        'Bottom Right' => [1, 1, 1, 1], 'Stretch' => [0, 0, 1, 1],
    ];

    private array $draft;
    private readonly CanvasLayer $preview;
    private readonly GameUi $ui;
    private readonly AnimationHistory $history;
    private TextDialog|AnimationChoice|null $dialog = null;
    private ?int $selected = null;
    private int $first = 0;
    private int $propertyScroll = 0;
    /** @var array{int, float, float, bool, array}|null */
    private ?array $drag = null;

    /** @param list<string> $sceneNames @param Closure(array): void $apply */
    public function __construct(
        public readonly Scene $scene,
        CanvasLayer $layer,
        private readonly array $sceneNames,
        private readonly Closure $apply,
    ) {
        $this->draft = $layer->definition();
        $this->preview = clone $layer;
        $this->ui = new GameUi();
        $this->history = new AnimationHistory();
    }

    public function viewport(array $window): ViewportProjection
    {
        [$x, $y, $width, $height] = self::canvas($window[0], $window[1]);
        $bounds = new ViewportBounds($x, $y, $width, $height, $window);
        return ViewportProjection::perspective($this->scene, $bounds, $this->scene->activeCamera(), showGrid: false);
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
            $this->finishDrag();
            return false;
        }
        [$cursorX, $cursorY] = $input->cursorPosition();
        $scroll = (int) round($input->scrollY());
        if ($cursorX < self::leftWidth($width) && $cursorY >= self::LIST_TOP) {
            $this->first -= $scroll * 3;
        } elseif ($cursorX >= self::rightEdge($width) && $cursorY >= self::HEADER) {
            $this->propertyScroll = max(0, $this->propertyScroll - $scroll * 32);
        }
        $this->limitScroll($height);

        foreach ($input->events() as $event) {
            if (isset($event['key'])) {
                $key = $event['key'];
                $modifiers = $event['modifiers'];
                $command = ($modifiers & (GLFW_MOD_SUPER | GLFW_MOD_CONTROL)) !== 0;
                if ($key === GLFW_KEY_ESCAPE) {
                    return true;
                }
                if ($command && $key === GLFW_KEY_S) {
                    $this->finishDrag();
                    ($this->apply)($this->draft);
                    return true;
                }
                if ($command && $key === GLFW_KEY_Z) {
                    $this->finishDrag();
                    $this->draft = $this->history->step($this->draft, ($modifiers & GLFW_MOD_SHIFT) !== 0) ?? $this->draft;
                    $this->select(isset($this->draft['widgets'][$this->selected]) ? $this->selected : null);
                    $this->preview->configure($this->draft);
                    $this->limitScroll($height);
                } elseif ($key === GLFW_KEY_DELETE || $key === GLFW_KEY_BACKSPACE) {
                    $this->delete();
                }
                continue;
            }
            if (($event['button'] ?? null) !== GLFW_MOUSE_BUTTON_LEFT) {
                continue;
            }
            if ($event['action'] === GLFW_RELEASE) {
                $this->moveDrag($event['x'], $event['y'], $width, $height);
                $this->finishDrag();
            } elseif ($event['action'] === GLFW_PRESS) {
                if ($this->press($event['x'], $event['y'], $width, $height)) {
                    return true;
                }
                if ($this->dialog !== null) {
                    return false;
                }
            }
        }
        if ($input->isMouseDown(GLFW_MOUSE_BUTTON_LEFT)) {
            $this->moveDrag($cursorX, $cursorY, $width, $height);
        } else {
            $this->finishDrag();
        }
        return false;
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        $left = self::leftWidth($width);
        $right = self::rightEdge($width);
        [$x, $y, $w, $h] = self::canvas($width, $height);
        AnimationUi::rect($context, 0, 0, $width, self::HEADER, AnimationUi::PANEL);
        AnimationUi::rect($context, 0, self::HEADER, $left, $height - self::HEADER, AnimationUi::PANEL);
        AnimationUi::rect($context, $right, self::HEADER, $width - $right, $height - self::HEADER, AnimationUi::PANEL);
        AnimationUi::text($context, '2D Overlay / ' . $this->preview->name, 12, 19, $width - 178);
        AnimationUi::text($context, "$width x $height", $x, $y - 19, $w, AnimationUi::MUTED);
        $context->save();
        $context->scissor($x, $y, $w, $h);
        $context->translate($x, $y);
        $context->scale($w / $width, $h / $height);
        Hud::withTextRenderer(null,
            fn () => $this->ui->draw($context, $width, $height, array_values($this->preview->controls()), $this->scene->overlayTheme));
        $context->restore();
        $context->beginPath();
        $context->rect($x, $y, $w, $h);
        $context->strokeColori(...AnimationUi::LINE);
        $context->strokeWidth(1);
        $context->stroke();
        if ($this->selected !== null) {
            $context->save();
            $context->scissor($x, $y, $w + 1, $h + 1);
            $bounds = $this->screenBounds($this->selected, $width, $height);
            $context->beginPath();
            $context->rect(...$bounds);
            $context->strokeColori(...AnimationUi::ACCENT);
            $context->strokeWidth(1.5);
            $context->stroke();
            [$handleX, $handleY, $handleW, $handleH] = self::handle($bounds);
            AnimationUi::rect($context, $handleX, $handleY, $handleW, $handleH, AnimationUi::ACCENT, 2);
            $context->restore();
        }
        foreach ($this->buttons($width, $height) as [$bounds, $label, $active]) {
            AnimationUi::button($context, $bounds, $label, $active);
        }
        if ($this->selected === null) {
            AnimationUi::text($context, 'Select a control', $right + 10, self::HEADER + 17, $width - $right - 20, AnimationUi::MUTED);
        } else {
            $context->save();
            $context->scissor($right, self::HEADER, $width - $right, $height - self::HEADER);
            foreach ($this->properties($width, $height) as [$bounds, $label]) {
                AnimationUi::button($context, $bounds, $label);
            }
            $context->restore();
        }
        for ($row = 0; $row < self::listRows($height); ++$row) {
            $index = $row + $this->first;
            $widget = $this->draft['widgets'][$index] ?? null;
            if ($widget === null) {
                break;
            }
            AnimationUi::button($context, $this->row($row, $width), $widget['name'], $index === $this->selected);
        }
        $this->dialog?->draw($context, $width, $height);
    }

    private function press(float $x, float $y, int $width, int $height): bool
    {
        foreach ($this->buttons($width, $height) as $key => [$bounds]) {
            if (!AnimationUi::hit($bounds, $x, $y)) {
                continue;
            }
            if ($key === 'cancel' || $key === 'apply') {
                if ($key === 'apply') {
                    ($this->apply)($this->draft);
                }
                return true;
            }
            match ($key) {
                'add' => $this->chooseControl($height),
                'visible', 'menuInput' => $this->toggleLayer($key),
                'up' => $this->reorder(-1),
                'down' => $this->reorder(1),
                'delete' => $this->delete(),
            };
            return false;
        }
        for ($row = 0; $row < self::listRows($height); ++$row) {
            $index = $row + $this->first;
            if (isset($this->draft['widgets'][$index]) && AnimationUi::hit($this->row($row, $width), $x, $y)) {
                $this->select($index);
                return false;
            }
        }
        if ($this->selected !== null && $x >= self::rightEdge($width) && $y >= self::HEADER) {
            foreach ($this->properties($width, $height) as $key => [$bounds]) {
                if (AnimationUi::hit($bounds, $x, $y)) {
                    $this->editProperty($key, $width, $height);
                    return false;
                }
            }
        }
        if (AnimationUi::hit(self::canvas($width, $height), $x, $y)) {
            $this->beginDrag($x, $y, $width, $height);
        }
        return false;
    }

    private function chooseControl(int $height): void
    {
        $types = array_keys(OverlayWidget::SIZES);
        $this->dialog = new AnimationChoice('Add Overlay Control', array_combine($types, $types),
            function (string $type) use ($height): void {
                $before = $this->draft;
                $baseName = $name = str_replace(' ', '', $type);
                $taken = array_column($this->draft['widgets'], 'name');
                for ($number = 2; in_array($name, $taken, true); ++$number) {
                    $name = $baseName . $number;
                }
                [$w, $h] = OverlayWidget::SIZES[$type];
                $offset = count($taken) % 7 * 10;
                $x = -$w / 2 + $offset;
                $y = -$h / 2 + $offset;
                $this->draft['widgets'][] = OverlayWidget::fromRecord([
                    'name' => $name, 'type' => $type, 'text' => $type,
                    'anchors' => self::ANCHORS['Center'], 'offsets' => [$x, $y, $x + $w, $y + $h],
                    'value' => $type === 'Progress Bar' ? 0.65 : 0.0,
                ])->record();
                $this->select(count($taken));
                $this->first = max($this->first, count($taken) - self::listRows($height) + 1);
                $this->commit($before);
            });
    }

    private function toggleLayer(string $key): void
    {
        $before = $this->draft;
        $this->draft[$key] = !$this->draft[$key];
        $this->commit($before);
    }

    private function editProperty(string $key, int $width, int $height): void
    {
        $widget = $this->draft['widgets'][$this->selected];
        $layout = new Layout($widget['anchors'], $widget['offsets']);
        [$left, $top, $w, $h] = $layout->bounds($width, $height);
        if ($key === 'name' || $key === 'text') {
            $this->dialog = new TextDialog(ucfirst($key), $key === 'name' ? 'Name used by gameplay scripts' : 'Text shown in the game',
                'Apply', function (string $text) use ($key, $widget): void {
                    if ($key === 'name' && ($text === '' || ($text !== $widget['name']
                        && in_array($text, array_column($this->draft['widgets'], 'name'), true)))) {
                        throw new RuntimeException('Enter a unique control name.');
                    }
                    $this->changeWidget([$key => $text]);
                }, path: $widget[$key]);
        } elseif ($key === 'anchor') {
            $names = array_keys(self::ANCHORS);
            $this->dialog = new AnimationChoice('Set Control Anchor', array_combine($names, $names),
                function (string $name) use ($w, $h): void {
                    [$x, $y] = self::ANCHORS[$name];
                    $left = self::anchorOffset($x, $w);
                    $top = self::anchorOffset($y, $h);
                    $offsets = $name === 'Stretch' ? [16, 16, -16, -16] : [$left, $top, $left + $w, $top + $h];
                    $this->changeWidget(['anchors' => self::ANCHORS[$name], 'offsets' => $offsets]);
                });
        } elseif ($key === 'action') {
            $this->chooseAction();
        } elseif ($key === 'visible') {
            $this->changeWidget(['visible' => !$widget['visible']]);
        } elseif ($key === 'checked') {
            $this->changeWidget(['value' => $widget['value'] >= 0.5 ? 0.0 : 1.0]);
        } elseif ($key === 'value') {
            $this->dialog = AnimationUi::numericField('Initial Value', 'Enter a value from 0 to 1', $widget['value'],
                function (float $value): void {
                    if ($value < 0 || $value > 1) {
                        throw new RuntimeException('Enter a value from 0 to 1.');
                    }
                    $this->changeWidget(['value' => $value]);
                });
        } else {
            $value = ['x' => $left, 'y' => $top, 'width' => $w, 'height' => $h][$key];
            $this->dialog = AnimationUi::numericField(ucfirst($key), 'Logical viewport pixels', $value,
                function (float $next) use ($key, $value, $widget, $width, $height): void {
                    if (($key === 'width' || $key === 'height') && $next < 1) {
                        throw new RuntimeException('Enter at least 1 pixel.');
                    }
                    $offsets = $widget['offsets'];
                    $anchors = $widget['anchors'];
                    if ($key === 'width') {
                        $offsets[2] = $offsets[0] + $next - ($anchors[2] - $anchors[0]) * $width;
                    } elseif ($key === 'height') {
                        $offsets[3] = $offsets[1] + $next - ($anchors[3] - $anchors[1]) * $height;
                    } else {
                        $edge = $key === 'x' ? 0 : 1;
                        $offsets[$edge] += $next - $value;
                        $offsets[$edge + 2] += $next - $value;
                    }
                    $this->changeWidget(['offsets' => $offsets]);
                });
        }
    }

    private function chooseAction(): void
    {
        $choices = ['signal' => 'Emit Pressed Signal', 'hide' => 'Hide This Layer', 'quit' => 'Quit Game'];
        foreach ($this->sceneNames as $name) {
            $choices['scene:' . $name] = 'Switch to ' . $name;
        }
        $this->dialog = new AnimationChoice('Button Action', $choices, function (string $choice): void {
            [$action, $target] = array_pad(explode(':', $choice, 2), 2, '');
            $this->changeWidget(['action' => $action, 'target' => $target]);
        });
    }

    private static function anchorOffset(float $at, float $size): float
    {
        return match ($at) {
            0.0 => 16.0,
            1.0 => -16.0 - $size,
            default => -$size / 2,
        };
    }

    private function beginDrag(float $x, float $y, int $width, int $height): void
    {
        if ($this->selected !== null && AnimationUi::hit(self::handle($this->screenBounds($this->selected, $width, $height)), $x, $y)) {
            $this->drag = [$this->selected, $x, $y, true, $this->draft];
            return;
        }
        foreach (array_reverse($this->draft['widgets'], true) as $index => $widget) {
            if ($widget['visible'] && AnimationUi::hit($this->screenBounds($index, $width, $height), $x, $y)) {
                $this->select($index);
                $this->drag = [$index, $x, $y, false, $this->draft];
                return;
            }
        }
        $this->select(null);
    }

    private function moveDrag(float $x, float $y, int $width, int $height): void
    {
        if ($this->drag === null) {
            return;
        }
        [$index, $startX, $startY, $resize, $before] = $this->drag;
        $widget = $before['widgets'][$index];
        [, , $previewWidth, $previewHeight] = self::canvas($width, $height);
        $dx = round(($x - $startX) * $width / $previewWidth);
        $dy = round(($y - $startY) * $height / $previewHeight);
        [$left, $top, $right, $bottom] = $widget['offsets'];
        if ($resize) {
            [, , $w, $h] = (new Layout($widget['anchors'], $widget['offsets']))->bounds($width, $height);
            $offsets = [$left, $top, $right + max(1.0 - $w, $dx), $bottom + max(1.0 - $h, $dy)];
        } else {
            $offsets = [$left + $dx, $top + $dy, $right + $dx, $bottom + $dy];
        }
        if ($this->draft['widgets'][$index]['offsets'] != $offsets) {
            $this->draft['widgets'][$index]['offsets'] = $offsets;
            $this->preview->configure($this->draft);
        }
    }

    private function finishDrag(): void
    {
        if ($this->drag !== null) {
            $this->history->record($this->drag[4], $this->draft);
            $this->drag = null;
        }
    }

    private function delete(): void
    {
        $this->finishDrag();
        if ($this->selected !== null) {
            $before = $this->draft;
            array_splice($this->draft['widgets'], $this->selected, 1);
            $this->select(null);
            $this->commit($before);
        }
    }

    private function reorder(int $step): void
    {
        if ($this->selected === null || !isset($this->draft['widgets'][$this->selected + $step])) {
            return;
        }
        $before = $this->draft;
        $from = $this->selected;
        $to = $from + $step;
        [$this->draft['widgets'][$from], $this->draft['widgets'][$to]] =
            [$this->draft['widgets'][$to], $this->draft['widgets'][$from]];
        $this->select($to);
        $this->commit($before);
    }

    private function select(?int $index): void
    {
        $this->selected = $index;
        $this->propertyScroll = 0;
    }

    private function changeWidget(array $changes): void
    {
        $before = $this->draft;
        $record = array_replace($this->draft['widgets'][$this->selected], $changes);
        try {
            $this->draft['widgets'][$this->selected] = OverlayWidget::fromRecord($record)->record();
        } catch (InvalidArgumentException $error) {
            throw new RuntimeException($error->getMessage(), previous: $error);
        }
        $this->commit($before);
    }

    private function commit(array $before): void
    {
        $this->preview->configure($this->draft);
        $this->history->record($before, $this->draft);
    }

    private function limitScroll(int $height): void
    {
        $this->first = max(0, min($this->first, count($this->draft['widgets']) - self::listRows($height)));
        $this->propertyScroll = min($this->propertyScroll, max(0, self::HEADER + self::ROW * 10 + 24 - $height));
    }

    private static function leftWidth(int $width): int
    {
        return min(176, intdiv($width, 4));
    }

    private static function rightEdge(int $width): int
    {
        return $width - min(232, intdiv($width, 3));
    }

    /** @return array{int, int, int, int} */
    private static function canvas(int $width, int $height): array
    {
        $left = self::leftWidth($width);
        $space = self::rightEdge($width) - $left;
        $availableHeight = max(1, $height - self::HEADER - 42);
        $scale = min(max(1, $space - 24) / $width, $availableHeight / $height);
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        return [$left + intdiv($space - $w, 2), self::HEADER + 27 + intdiv($availableHeight - $h, 2), $w, $h];
    }

    private function screenBounds(int $index, int $width, int $height): array
    {
        $widget = $this->draft['widgets'][$index];
        [$x, $y, $w, $h] = (new Layout($widget['anchors'], $widget['offsets']))->bounds($width, $height);
        [$left, $top, $previewWidth, $previewHeight] = self::canvas($width, $height);
        $sx = $previewWidth / $width;
        $sy = $previewHeight / $height;
        return [$left + $x * $sx, $top + $y * $sy, $w * $sx, $h * $sy];
    }

    private static function handle(array $bounds): array
    {
        return [$bounds[0] + $bounds[2] - 8, $bounds[1] + $bounds[3] - 8, 9, 9];
    }

    private static function listRows(int $height): int
    {
        return max(0, intdiv($height - self::LIST_TOP - 77, self::ROW));
    }

    private function row(int $row, int $width): array
    {
        return [8, self::LIST_TOP + $row * self::ROW, self::leftWidth($width) - 16, self::ROW - 3];
    }

    private function buttons(int $width, int $height): array
    {
        $left = self::leftWidth($width);
        $column = $left - 16;
        $half = ($column - 4) / 2;
        $buttons = [
            'apply' => [[$width - 78, 10, 70, 28], 'Apply', true],
            'cancel' => [[$width - 154, 10, 70, 28], 'Cancel', false],
            'add' => [[8, 116, $column, 28], '+ Add Control', true],
            'visible' => [[8, 54, $column, 26], $this->draft['visible'] ? 'Starts Visible' : 'Starts Hidden', $this->draft['visible']],
            'menuInput' => [[8, 85, $column, 26], $this->draft['menuInput'] ? 'Menu Input On' : 'Menu Input Off', $this->draft['menuInput']],
        ];
        if ($this->selected !== null && $height >= self::LIST_TOP + 77) {
            $buttons['up'] = [[8, $height - 67, $half, 27], 'Up', false];
            $buttons['down'] = [[12 + $half, $height - 67, $half, 27], 'Down', false];
            $buttons['delete'] = [[8, $height - 34, $column, 26], 'Delete', false];
        }
        return $buttons;
    }

    private function properties(int $width, int $height): array
    {
        $widget = $this->draft['widgets'][$this->selected];
        $bounds = (new Layout($widget['anchors'], $widget['offsets']))->bounds($width, $height);
        $labels = ['name' => 'Name  ' . $widget['name']];
        if (in_array($widget['type'], ['Label', 'Button', 'Check Box'], true)) {
            $labels['text'] = 'Text  ' . $widget['text'];
        }
        if ($widget['type'] === 'Button') {
            $labels['action'] = 'Action  ' . match ($widget['action']) {
                'hide' => 'Hide Layer', 'quit' => 'Quit', 'scene' => $widget['target'], default => 'Signal',
            };
        } elseif ($widget['type'] === 'Check Box') {
            $labels['checked'] = $widget['value'] >= 0.5 ? 'Checked' : 'Unchecked';
        } elseif (in_array($widget['type'], ['Slider', 'Progress Bar'], true)) {
            $labels['value'] = 'Value  ' . AnimationUi::number($widget['value']);
        }
        $anchor = array_search($widget['anchors'], self::ANCHORS);
        $labels['anchor'] = 'Anchor  ' . ($anchor === false ? 'Custom' : $anchor);
        foreach (['x', 'y', 'width', 'height'] as $index => $key) {
            $labels[$key] = ucfirst($key) . '  ' . AnimationUi::number($bounds[$index]);
        }
        $labels['visible'] = $widget['visible'] ? 'Visible' : 'Hidden';
        $x = self::rightEdge($width) + 8;
        $y = self::HEADER + 8 - $this->propertyScroll;
        $properties = [];
        foreach ($labels as $key => $label) {
            $properties[$key] = [[$x, $y, $width - $x - 8, self::ROW - 3], $label];
            $y += self::ROW;
        }
        return $properties;
    }
}
