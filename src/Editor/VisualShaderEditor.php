<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Input;
use GameEngine\Rendering\Hud;
use GameEngine\Scene\VisualShader;
use GL\VectorGraphics\VGContext;
use InvalidArgumentException;

/** @internal Surface graph editor for a material resource. */
final class VisualShaderEditor
{
    private const NODE_WIDTH = 128;
    private const NODE_HEADER = 28;
    private const PORT_SPACING = 21;
    private array $nodes = [];
    private int $nextId = 1;
    private ?int $selected = null;
    private ?int $from = null;
    /** @var array{int, float, float}|null */
    private ?array $drag = null;
    private ?TextDialog $colorDialog = null;
    private string $message = '';

    /** @param Closure(VisualShader): void $save */
    public function __construct(VisualShader $graph, private readonly Closure $save)
    {
        foreach ($graph->nodes as $node) {
            $this->nodes[$node['id']] = $node;
            $this->nextId = max($this->nextId, $node['id'] + 1);
        }
    }

    public function update(Input $input, int $width, int $height): bool
    {
        if ($this->colorDialog !== null) {
            if ($this->colorDialog->update($input, $width, $height)) {
                $this->colorDialog = null;
            }
            return false;
        }
        if (!$input->isFocused()) {
            $this->drag = null;
            return false;
        }
        if ($input->wasPressed(GLFW_KEY_ESCAPE)) {
            if ($this->from !== null) {
                $this->from = null;
                return false;
            }
            return true;
        }
        if ($input->wasPressed(GLFW_KEY_DELETE) || $input->wasPressed(GLFW_KEY_BACKSPACE)) {
            $this->removeSelected();
        }
        if ($input->wasPressed(GLFW_KEY_ENTER) && ($this->nodes[$this->selected]['type'] ?? null) === 'Color') {
            $this->editColor($this->selected);
            return false;
        }
        foreach ($input->mousePresses(GLFW_MOUSE_BUTTON_LEFT) as [$x, $y]) {
            foreach ($this->buttons($width) as $label => [$left, $top, $buttonWidth, $buttonHeight]) {
                if ($x < $left || $x >= $left + $buttonWidth || $y < $top || $y >= $top + $buttonHeight) {
                    continue;
                }
                if ($label === 'Apply') {
                    ($this->save)(new VisualShader(array_values($this->nodes)));
                    return true;
                }
                if ($label === 'Close') {
                    return true;
                }
                $id = $this->nextId++;
                $this->selected = $id;
                $this->nodes[$id] = ['id' => $id, 'type' => $label, 'x' => 20 + 25 * ($id % 7), 'y' => 125 + 23 * ($id % 8),
                    'inputs' => array_fill(0, VisualShader::INPUTS[$label], null)];
                continue 2;
            }
            $this->pressNode($x, $y);
        }
        if ($this->drag !== null) {
            if ($input->isMouseDown(GLFW_MOUSE_BUTTON_LEFT)) {
                [$id, $dx, $dy] = $this->drag;
                [$x, $y] = $input->cursorPosition();
                $this->nodes[$id]['x'] = max(4, min($width - self::NODE_WIDTH - 8, (int) round($x - $dx)));
                $this->nodes[$id]['y'] = max(86, min($height - self::NODE_HEADER - 34, (int) round($y - $dy)));
            } else {
                $this->drag = null;
            }
        }

        return false;
    }

    private function pressNode(float $x, float $y): void
    {
        $this->message = '';
        foreach (array_reverse($this->nodes, true) as $id => $node) {
            $left = $node['x'];
            $top = $node['y'];
            if ($node['type'] !== 'Output' && hypot($x - $left - self::NODE_WIDTH, $y - $top - 39) <= 10) {
                $this->from = $id;
                $this->selected = $id;
                return;
            }
            foreach ($node['inputs'] as $port => $old) {
                if (hypot($x - $left, $y - $top - 39 - $port * self::PORT_SPACING) <= 10) {
                    $this->nodes[$id]['inputs'][$port] = $this->from;
                    try {
                        new VisualShader(array_values($this->nodes));
                        $this->from = null;
                    } catch (InvalidArgumentException $exception) {
                        $this->nodes[$id]['inputs'][$port] = $old;
                        $this->message = $exception->getMessage();
                    }
                    return;
                }
            }
            if ($x >= $left && $x <= $left + self::NODE_WIDTH && $y >= $top && $y <= $top + $this->nodeHeight($node)) {
                $this->selected = $id;
                $this->drag = [$id, $x - $left, $y - $top];
                return;
            }
        }
        $this->selected = $this->from = null;
    }

    private function removeSelected(): void
    {
        if ($this->selected === null || $this->nodes[$this->selected]['type'] === 'Output') {
            return;
        }
        $id = $this->selected;
        unset($this->nodes[$id]);
        foreach ($this->nodes as &$node) {
            foreach ($node['inputs'] as &$input) {
                if ($input === $id) {
                    $input = null;
                }
            }
            unset($input);
        }
        unset($node);
        if ($this->from === $id) {
            $this->from = null;
        }
        $this->selected = null;
    }

    private function editColor(int $id): void
    {
        $color = $this->nodes[$id]['color'] ?? [0.3, 0.6, 0.9];
        $this->colorDialog = new TextDialog('Shader Color', 'Hex RGB color', 'Apply', function (string $value) use ($id): void {
            if (preg_match('/\A#?([0-9a-f]{6})\z/i', $value, $match) !== 1) {
                throw new \RuntimeException('Enter a six-digit RGB color.');
            }
            $this->nodes[$id]['color'] = array_map(static fn (string $byte): float => hexdec($byte) / 255.0, str_split($match[1], 2));
        }, path: sprintf('%02X%02X%02X', ...array_map(static fn (float $value): int => (int) round($value * 255), $color)),
            placeholder: 'Hex RGB');
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        self::rect($context, 0, 0, $width, $height, [23, 28, 38, 255]);
        self::rect($context, 0, 0, $width, 83, [34, 41, 53, 255]);
        Hud::drawBitmapText($context, 'Visual Shader', 14, 17, 2);
        $context->save();
        $context->scissor(0, 83, $width, max(0, $height - 113));
        foreach ($this->nodes as $node) {
            foreach ($node['inputs'] as $port => $input) {
                if ($input === null) {
                    continue;
                }
                $source = $this->nodes[$input];
                $x = $source['x'] + self::NODE_WIDTH;
                $y = $source['y'] + 39;
                $endY = $node['y'] + 39 + $port * self::PORT_SPACING;
                $context->beginPath();
                $context->moveTo($x, $y);
                $context->bezierTo($x + 65, $y, $node['x'] - 65, $endY, $node['x'], $endY);
                $context->strokeColori(128, 191, 251, 255);
                $context->strokeWidth(2.0);
                $context->stroke();
            }
        }
        foreach ($this->nodes as $id => $node) {
            [$x, $y] = [$node['x'], $node['y']];
            self::rect($context, $x, $y, self::NODE_WIDTH, $this->nodeHeight($node), [43, 51, 66, 255]);
            self::rect($context, $x, $y, self::NODE_WIDTH, self::NODE_HEADER, $id === $this->selected ? [52, 100, 158, 255] : [54, 67, 89, 255]);
            Hud::drawBitmapText($context, $node['type'], $x + 9, $y + 9, 2);
            if ($node['type'] !== 'Output') {
                $this->port($context, $x + self::NODE_WIDTH, $y + 39, $id === $this->from);
            }
            foreach ($node['inputs'] as $port => $input) {
                $portY = $y + 39 + $port * self::PORT_SPACING;
                $this->port($context, $x, $portY, $input !== null);
                $label = match ($node['type']) {
                    'Mix' => ['A', 'B', 'Weight'][$port],
                    'Multiply' => ['A', 'B'][$port],
                    'Output' => 'Color',
                    default => 'Value',
                };
                Hud::drawBitmapText($context, $label, $x + 12, $portY - 5, 2);
            }
            if ($node['type'] === 'Color') {
                $channels = array_map(static fn (float $value): int => (int) round($value * 255), $node['color'] ?? [0.3, 0.6, 0.9]);
                self::rect($context, $x + 12, $y + 32, 30, 14, [...$channels, 255]);
            }
        }
        $context->restore();
        foreach ($this->buttons($width) as $label => [$x, $y, $w, $h]) {
            self::rect($context, $x, $y, $w, $h, $label === 'Apply' ? [42, 92, 151, 255] : [54, 64, 79, 255]);
            Hud::drawBitmapText($context, $label, $x + 6, $y + 7, 2);
        }
        self::rect($context, 0, $height - 30, $width, 30, [34, 41, 53, 255]);
        $tip = $this->message !== '' ? $this->message : 'Click ports to connect. Drag cards. Enter edits a Color node.';
        Hud::drawBitmapText($context, $tip, 12, $height - 20, 2, [180, 197, 218, 255]);
        $this->colorDialog?->draw($context, $width, $height);
    }

    private function nodeHeight(array $node): int
    {
        return 34 + max(1, count($node['inputs'])) * self::PORT_SPACING;
    }

    private function port(VGContext $context, int $x, int $y, bool $linked): void
    {
        $context->beginPath();
        $context->circle($x, $y, 5.0);
        $context->fillColori(...($linked ? [99, 220, 201, 255] : [181, 198, 220, 255]));
        $context->fill();
    }

    /** @return array<string, array{int, int, int, int}> */
    private function buttons(int $width): array
    {
        $buttons = ['Apply' => [$width - 243, 8, 55, 24], 'Close' => [$width - 180, 8, 55, 24]];
        $left = 12;
        foreach (array_keys(VisualShader::INPUTS) as $type) {
            if ($type !== 'Output') {
                $buttonWidth = strlen($type) * 8 + 12;
                $buttons[$type] = [$left, 46, $buttonWidth, 24];
                $left += $buttonWidth + 6;
            }
        }
        return $buttons;
    }

    private static function rect(VGContext $context, int $x, int $y, int $w, int $h, array $color): void
    {
        $context->beginPath();
        $context->roundedRect($x, $y, $w, $h, 4);
        $context->fillColori(...$color);
        $context->fill();
    }
}
