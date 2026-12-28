<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use GameEngine\UI\Control;
use GameEngine\UI\OverlayWidget;
use InvalidArgumentException;

/** Holds screen-space controls independently of the scene camera and world transforms. */
final class CanvasLayer extends Entity
{
    public bool $visible = true;
    public bool $menuInput = false;
    /** @var array<string, OverlayWidget> */
    private array $widgets = [];
    /** @var array<string, Control>|null */
    private ?array $controls = null;
    /** @var list<array{string, string}> */
    private array $actions = [];

    public function __construct(string $name = 'CanvasLayer')
    {
        parent::__construct(null, $name);
    }

    public function configure(array $definition): void
    {
        $visible = $definition['visible'] ?? true;
        $menuInput = $definition['menuInput'] ?? false;
        $records = $definition['widgets'] ?? [];
        if (!is_bool($visible) || !is_bool($menuInput) || !is_array($records) || !array_is_list($records)) {
            throw new InvalidArgumentException('Invalid CanvasLayer properties.');
        }
        $widgets = [];
        foreach ($records as $record) {
            $widget = OverlayWidget::fromRecord($record);
            if (isset($widgets[$widget->name])) {
                throw new InvalidArgumentException('Control names must be unique within a CanvasLayer.');
            }
            $widgets[$widget->name] = $widget;
        }
        $this->visible = $visible;
        $this->menuInput = $menuInput;
        $this->widgets = $widgets;
        $this->controls = null;
        $this->actions = [];
    }

    public function definition(): array
    {
        return [
            'visible' => $this->visible, 'menuInput' => $this->menuInput,
            'widgets' => array_values(array_map(static fn (OverlayWidget $widget): array => $widget->record(), $this->widgets)),
        ];
    }

    public function control(string $name): ?Control
    {
        return $this->controls()[$name] ?? null;
    }

    /** @return array<string, Control> */
    public function controls(): array
    {
        if ($this->controls === null) {
            $this->controls = [];
            foreach ($this->widgets as $name => $widget) {
                $this->controls[$name] = $widget->control(
                    function () use ($widget): void {
                        if ($widget->action !== 'signal') {
                            $this->actions[] = [$widget->action, $widget->target];
                        }
                        $this->emitSignal('pressed', $widget->name);
                    },
                    fn (bool|float $value) => $this->emitSignal('changed', $widget->name, $value),
                );
            }
        }
        return $this->controls;
    }

    /** @internal @return list<array{string, string}> */
    public function takeActions(): array
    {
        $actions = $this->actions;
        $this->actions = [];
        return $actions;
    }

    public function __clone(): void
    {
        parent::__clone();
        $this->controls = null;
        $this->actions = [];
    }
}
