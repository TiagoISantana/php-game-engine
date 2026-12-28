<?php

declare(strict_types=1);

namespace GameEngine;

use GameEngine\Gameplay\InputMap;
use GLFWwindow;

final class Input
{
    /** @var list<array{key: int, modifiers: int}|array{text: string}|array{button: int, action: int, x: float, y: float, time: float}|array{paths: list<string>, x: float, y: float}> */
    private array $events = [];

    private float $scrollY = 0.0;
    /** @var array{float, float}|null */
    private ?array $mouseSample = null;
    /** @var array{float, float}|null */
    private ?array $mouseDelta = null;
    private bool $uiPointerCaptured = false;
    private bool $gameplayInputBlocked = false;

    private ?InputMap $inputMap = null;
    private bool $actionsSampled = false;
    /** @var array<string, float> */
    private array $actionStrengths = [];
    /** @var array<string, true> */
    private array $actionPresses = [];
    /** @var array<string, true> */
    private array $actionReleases = [];
    /** @var array<int, array{buttons: array, axes: array}>|null */
    private ?array $gamepads = null;
    /** @var array<int, array<int, true>> Trigger axes that have reported a nonzero value. */
    private array $seenGamepadTriggers = [];

    /** @internal Created by Engine for the active window. */
    public function __construct(private readonly GLFWwindow $window)
    {
        glfwSetKeyCallback($window, function (int $key, int $scancode, int $action, int $mods): void {
            if ($key !== GLFW_KEY_UNKNOWN && $action === GLFW_PRESS) {
                $this->events[] = ['key' => $key, 'modifiers' => $mods];
            }
        });
        glfwSetCharCallback($window, function (int $codepoint): void {
            $this->events[] = ['text' => html_entity_decode("&#$codepoint;", ENT_QUOTES | ENT_HTML5, 'UTF-8')];
        });
        glfwSetMouseButtonCallback($window, function (int $button, int $action, int $mods): void {
            [$x, $y] = $this->cursorPosition();
            $this->events[] = ['button' => $button, 'action' => $action, 'x' => $x, 'y' => $y, 'time' => glfwGetTime()];
        });
        glfwSetScrollCallback($window, function (float $x, float $y): void {
            $this->scrollY += $y;
        });
        glfwSetWindowFocusCallback($window, function (): void {
            $this->resetMouseSample();
        });
        glfwSetDropCallback($window, function (int|array $countOrPaths, array $paths = []): void {
            // PHP-GLFW can pass the path count before the array.
            [$x, $y] = $this->cursorPosition();
            $this->events[] = ['paths' => is_array($countOrPaths) ? $countOrPaths : $paths, 'x' => $x, 'y' => $y];
        });
    }

    public function isDown(int $key): bool
    {
        return glfwGetKey($this->window, $key) === GLFW_PRESS;
    }

    public function wasPressed(int $key): bool
    {
        foreach ($this->events as $event) {
            if (($event['key'] ?? null) === $key) {
                return true;
            }
        }

        return false;
    }

    /** @internal Samples gameplay controls before running the frame callbacks. */
    public function updateActions(InputMap $map): void
    {
        if ($this->inputMap !== $map) {
            $this->inputMap = $map;
            $this->actionStrengths = [];
            $this->actionsSampled = false;
        }
        $this->sampleActions();
    }

    /** Returns the greatest strength among the action's bindings, from 0 to 1. */
    public function getActionStrength(string $action): float
    {
        $this->sampleActions();
        return $this->actionStrengths[$action] ?? 0.0;
    }

    public function isActionPressed(string $action): bool
    {
        return $this->getActionStrength($action) > 0.0;
    }

    public function isActionJustPressed(string $action): bool
    {
        $this->sampleActions();
        return isset($this->actionPresses[$action]);
    }

    public function isActionJustReleased(string $action): bool
    {
        $this->sampleActions();
        return isset($this->actionReleases[$action]);
    }

    private function sampleActions(): void
    {
        if ($this->actionsSampled) {
            return;
        }
        $this->actionsSampled = true;
        $previous = $this->actionStrengths;
        $this->actionStrengths = $this->actionPresses = $this->actionReleases = [];
        if (!$this->isFocused()) {
            $this->actionReleases = array_fill_keys(array_keys(array_filter($previous)), true);
            return;
        }

        $map = $this->inputMap ??= new InputMap();
        $gamepads = $this->gamepads();
        $pressedKeys = array_fill_keys(array_column($this->keyPresses(), 0), true);
        foreach ($map->actions() as $name => $bindings) {
            $strength = 0.0;
            $keyPressed = false;
            foreach ($bindings as $binding) {
                if ($binding->type === 'key') {
                    $keyPressed = $keyPressed || isset($pressedKeys[$binding->code]);
                    $strength = $this->isDown($binding->code) ? 1.0 : $strength;
                    continue;
                }
                foreach ($gamepads as ['buttons' => $buttons, 'axes' => $axes]) {
                    $raw = $binding->gamepadStrength($buttons, $axes);
                    $strength = max($strength, ($raw - InputMap::DEADZONE) / (1.0 - InputMap::DEADZONE));
                }
            }
            $this->actionStrengths[$name] = $strength;
            $wasHeld = ($previous[$name] ?? 0.0) > 0.0;
            if (!$wasHeld && ($strength > 0.0 || $keyPressed)) {
                $this->actionPresses[$name] = true;
            }
            if ($strength === 0.0 && ($wasHeld || $keyPressed)) {
                $this->actionReleases[$name] = true;
            }
        }
    }

    /**
     * @internal Standardized controls for all connected, recognized gamepads.
     * @return array<int, array{buttons: array, axes: array}>
     */
    public function gamepads(): array
    {
        if ($this->gamepads !== null) {
            return $this->gamepads;
        }
        $this->gamepads = [];
        if (!function_exists('glfwGetGamepadAxes') || !function_exists('glfwGetGamepadButtons')) {
            return $this->gamepads;
        }
        $seenTriggers = [];
        for ($id = GLFW_JOYSTICK_1; $id <= GLFW_JOYSTICK_LAST; ++$id) {
            if (glfwJoystickIsGamepad($id) !== GLFW_TRUE) {
                continue;
            }
            // A device can disconnect between GLFW queries.
            $buttons = glfwGetGamepadButtons($id);
            $axes = glfwGetGamepadAxes($id);
            if ($buttons === [] || $axes === []) {
                continue;
            }
            foreach ([GLFW_GAMEPAD_AXIS_LEFT_TRIGGER, GLFW_GAMEPAD_AXIS_RIGHT_TRIGGER] as $axis) {
                // GLFW reports zero for an unavailable trigger, which also represents a half pull.
                if (($axes[$axis] ?? 0.0) != 0.0 || isset($this->seenGamepadTriggers[$id][$axis])) {
                    $seenTriggers[$id][$axis] = true;
                } else {
                    unset($axes[$axis]);
                }
            }
            $this->gamepads[$id] = ['buttons' => $buttons, 'axes' => $axes];
        }
        $this->seenGamepadTriggers = $seenTriggers;
        return $this->gamepads;
    }

    /** @return list<array{int, int}> Key codes and modifier masks in press order. */
    public function keyPresses(): array
    {
        $presses = [];
        foreach ($this->events as $event) {
            if (isset($event['key'])) {
                $presses[] = [$event['key'], $event['modifiers']];
            }
        }

        return $presses;
    }

    /** @return list<array{key: int, modifiers: int}|array{text: string}|array{button: int, action: int, x: float, y: float, time: float}|array{paths: list<string>, x: float, y: float}> Event dispatch order. */
    public function events(): array
    {
        return $this->events;
    }

    /** @return array{float, float} Cursor position in logical window coordinates. */
    public function cursorPosition(): array
    {
        $x = $y = 0.0;
        glfwGetCursorPos($this->window, $x, $y);

        return [$x, $y];
    }

    public function isMouseCaptured(): bool
    {
        return glfwGetInputMode($this->window, GLFW_CURSOR) === GLFW_CURSOR_DISABLED;
    }

    public function setMouseCaptured(bool $captured): void
    {
        if ($captured && $this->gameplayInputBlocked) {
            return;
        }
        $mode = $captured ? GLFW_CURSOR_DISABLED : GLFW_CURSOR_NORMAL;
        if (glfwGetInputMode($this->window, GLFW_CURSOR) !== $mode) {
            glfwSetInputMode($this->window, GLFW_CURSOR, $mode);
            $this->resetMouseSample();
        }
    }

    public function isUiPointerCaptured(): bool
    {
        return $this->uiPointerCaptured;
    }

    public function isGameplayInputBlocked(): bool
    {
        return $this->gameplayInputBlocked;
    }

    /** @internal */
    public function setUiCapture(bool $pointer, bool $gameplay): void
    {
        $this->uiPointerCaptured = $pointer;
        $this->gameplayInputBlocked = $gameplay;
    }

    /** @return array{float, float} Captured mouse movement, sampled once per update. */
    public function mouseDelta(): array
    {
        if (!$this->isMouseCaptured() || !$this->isFocused()) {
            $this->resetMouseSample();
            return [0.0, 0.0];
        }
        if ($this->mouseDelta === null) {
            [$x, $y] = $this->cursorPosition();
            [$previousX, $previousY] = $this->mouseSample ?? [$x, $y];
            $this->mouseSample = [$x, $y];
            $this->mouseDelta = [$x - $previousX, $y - $previousY];
        }

        return $this->mouseDelta;
    }

    private function resetMouseSample(): void
    {
        $this->mouseSample = null;
        $this->mouseDelta = null;
    }

    /** @return list<array{float, float}> Positions of this button's presses in the current update. */
    public function mousePresses(int $button): array
    {
        $presses = [];
        foreach ($this->mouseEvents($button) as [$action, $x, $y]) {
            if ($action === GLFW_PRESS) {
                $presses[] = [$x, $y];
            }
        }

        return $presses;
    }

    /** @return list<array{int, float, float}> Button actions and their cursor positions, in event order. */
    public function mouseEvents(int $button): array
    {
        $events = [];
        foreach ($this->events as $event) {
            if (($event['button'] ?? null) === $button) {
                $events[] = [$event['action'], $event['x'], $event['y']];
            }
        }

        return $events;
    }

    public function isMouseDown(int $button): bool
    {
        return glfwGetMouseButton($this->window, $button) === GLFW_PRESS;
    }

    public function scrollY(): float
    {
        return $this->scrollY;
    }

    public function isFocused(): bool
    {
        return glfwGetWindowAttrib($this->window, GLFW_FOCUSED) === GLFW_TRUE;
    }

    public function clipboardText(): string
    {
        return glfwGetClipboardString($this->window) ?? '';
    }

    public function setClipboardText(string $text): void
    {
        glfwSetClipboardString($this->window, $text);
    }

    public function setWindowTitle(string $title): void
    {
        glfwSetWindowTitle($this->window, $title);
    }

    public function requestClose(): void
    {
        glfwSetWindowShouldClose($this->window, GLFW_TRUE);
    }

    /** @return array{int, int, int, int} Logical window width and height, then framebuffer width and height. */
    public function viewportSize(): array
    {
        $width = $height = $framebufferWidth = $framebufferHeight = 0;
        glfwGetWindowSize($this->window, $width, $height);
        glfwGetFramebufferSize($this->window, $framebufferWidth, $framebufferHeight);

        return [$width, $height, $framebufferWidth, $framebufferHeight];
    }

    /** @internal Clears events consumed by the current update. */
    public function endFrame(): void
    {
        $this->events = [];
        $this->scrollY = 0.0;
        $this->mouseDelta = null;
        $this->actionsSampled = false;
        $this->gamepads = null;
        $this->setUiCapture(false, false);
    }
}
