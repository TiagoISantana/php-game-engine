<?php

declare(strict_types=1);

namespace GameEngine\UI;

use Closure;
use InvalidArgumentException;

/** @internal A saved control and its initial state. */
final class OverlayWidget
{
    public const SIZES = [
        'Panel' => [208, 128], 'Label' => [144, 28], 'Button' => [128, 34],
        'Progress Bar' => [144, 12], 'Check Box' => [144, 28], 'Slider' => [144, 28],
    ];

    private function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly Layout $layout,
        public readonly string $text,
        public readonly float $value,
        public readonly bool $visible,
        public readonly string $action,
        public readonly string $target,
    ) {
    }

    public static function fromRecord(mixed $record): self
    {
        if (!is_array($record)) {
            throw new InvalidArgumentException('Invalid overlay control.');
        }
        $name = $record['name'] ?? null;
        $type = $record['type'] ?? null;
        $text = $record['text'] ?? '';
        $value = $record['value'] ?? 0.0;
        $visible = $record['visible'] ?? true;
        $action = $record['action'] ?? 'signal';
        $target = $record['target'] ?? '';
        if (!is_string($name) || trim($name) === '' || str_contains($name, "\0")
            || !is_string($type) || !isset(self::SIZES[$type]) || !is_string($text) || !is_bool($visible)
            || (!is_int($value) && !is_float($value)) || !is_finite($value) || $value < 0.0 || $value > 1.0
            || !in_array($action, ['signal', 'hide', 'scene', 'quit'], true)
            || !is_string($target) || ($action === 'scene' && $target === '')
            || ($type !== 'Button' && $action !== 'signal')) {
            throw new InvalidArgumentException('Invalid overlay control properties.');
        }
        if (!is_array($record['anchors'] ?? null) || !is_array($record['offsets'] ?? null)) {
            throw new InvalidArgumentException('An overlay control needs a layout.');
        }
        $layout = new Layout($record['anchors'], $record['offsets']);

        return new self($name, $type, $layout, $text, (float) $value, $visible, $action, $target);
    }

    public function record(): array
    {
        return [
            'name' => $this->name, 'type' => $this->type, 'anchors' => $this->layout->anchors,
            'offsets' => $this->layout->offsets, 'text' => $this->text, 'value' => $this->value,
            'visible' => $this->visible, 'action' => $this->action, 'target' => $this->target,
        ];
    }

    /** @param Closure(): void $pressed @param Closure(bool|float): void $changed */
    public function control(Closure $pressed, Closure $changed): Control
    {
        $control = match ($this->type) {
            'Panel' => new Panel($this->layout),
            'Label' => new Label($this->layout, $this->text),
            'Button' => new Button($this->layout, $this->text, $pressed),
            'Progress Bar' => new ProgressBar($this->layout, $this->value),
            'Check Box' => new CheckBox($this->layout, $this->text, $changed, $this->value >= 0.5),
            'Slider' => new Slider($this->layout, $changed, $this->value),
        };
        $control->visible = $this->visible;

        return $control;
    }
}
