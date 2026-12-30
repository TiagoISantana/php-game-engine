<?php

declare(strict_types=1);

namespace GameEngine\Gameplay;

use RuntimeException;

/** Named gameplay actions and their alternative bindings. */
final class InputMap
{
    public const DEADZONE = 0.25;

    /** @var array<string, list<InputBinding>> */
    private array $actions;

    public function __construct()
    {
        $this->actions = self::defaults();
    }

    /** @return array<string, list<InputBinding>> */
    public function actions(): array
    {
        return $this->actions;
    }

    public function addAction(string $name): void
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,39}$/D', $name)) {
            throw new RuntimeException('Use up to 40 letters, digits or underscores. Start with a letter or underscore.');
        }
        if (isset($this->actions[$name])) {
            throw new RuntimeException('That input action already exists.');
        }
        $this->actions[$name] = [];
    }

    public function removeOrResetAction(string $name): void
    {
        $defaults = self::defaults();
        if (isset($defaults[$name])) {
            $this->actions[$name] = $defaults[$name];
        } else {
            unset($this->actions[$name]);
        }
    }

    public function isBuiltIn(string $name): bool
    {
        return isset(self::defaults()[$name]);
    }

    public function addBinding(string $name, InputBinding $binding): void
    {
        $bindings = $this->actions[$name] ?? throw new RuntimeException('Unknown input action.');
        foreach ($bindings as $existing) {
            if ($existing->record() === $binding->record()) {
                throw new RuntimeException('That control is already assigned to this action.');
            }
        }
        $this->actions[$name][] = $binding;
    }

    public function removeBinding(string $name, int $index): void
    {
        if (!isset($this->actions[$name][$index])) {
            throw new RuntimeException('Unknown input binding.');
        }
        array_splice($this->actions[$name], $index, 1);
    }

    /** @return array<string, list<array{type: string, code: int, direction?: int}>> */
    public function definition(): array
    {
        return array_map(static fn (array $bindings): array => array_map(
            static fn (InputBinding $binding): array => $binding->record(), $bindings,
        ), $this->actions);
    }

    public static function fromRecord(mixed $record): self
    {
        if (!is_array($record)) {
            throw new RuntimeException('Invalid project input map.');
        }
        $map = new self();
        foreach ($record as $name => $bindings) {
            if (!is_string($name) || !is_array($bindings) || !array_is_list($bindings)) {
                throw new RuntimeException('Invalid project input action.');
            }
            if ($map->isBuiltIn($name)) {
                $map->actions[$name] = [];
            } else {
                $map->addAction($name);
            }
            foreach ($bindings as $binding) {
                $map->addBinding($name, InputBinding::fromRecord($binding));
            }
        }
        return $map;
    }

    /** @return array<string, list<InputBinding>> */
    private static function defaults(): array
    {
        static $actions = null;
        return $actions ??= [
            'move_forward' => [InputBinding::key(GLFW_KEY_W), InputBinding::key(GLFW_KEY_UP),
                InputBinding::axis(GLFW_GAMEPAD_AXIS_LEFT_Y, -1), InputBinding::button(GLFW_GAMEPAD_BUTTON_DPAD_UP)],
            'move_backward' => [InputBinding::key(GLFW_KEY_S), InputBinding::key(GLFW_KEY_DOWN),
                InputBinding::axis(GLFW_GAMEPAD_AXIS_LEFT_Y), InputBinding::button(GLFW_GAMEPAD_BUTTON_DPAD_DOWN)],
            'move_left' => [InputBinding::key(GLFW_KEY_A), InputBinding::key(GLFW_KEY_LEFT),
                InputBinding::axis(GLFW_GAMEPAD_AXIS_LEFT_X, -1), InputBinding::button(GLFW_GAMEPAD_BUTTON_DPAD_LEFT)],
            'move_right' => [InputBinding::key(GLFW_KEY_D), InputBinding::key(GLFW_KEY_RIGHT),
                InputBinding::axis(GLFW_GAMEPAD_AXIS_LEFT_X), InputBinding::button(GLFW_GAMEPAD_BUTTON_DPAD_RIGHT)],
            'look_up' => [InputBinding::axis(GLFW_GAMEPAD_AXIS_RIGHT_Y, -1)],
            'look_down' => [InputBinding::axis(GLFW_GAMEPAD_AXIS_RIGHT_Y)],
            'look_left' => [InputBinding::axis(GLFW_GAMEPAD_AXIS_RIGHT_X, -1)],
            'look_right' => [InputBinding::axis(GLFW_GAMEPAD_AXIS_RIGHT_X)],
            'jump' => [InputBinding::key(GLFW_KEY_SPACE), InputBinding::button(GLFW_GAMEPAD_BUTTON_A)],
            'toggle_mouse_capture' => [InputBinding::key(GLFW_KEY_TAB)],
        ];
    }
}
