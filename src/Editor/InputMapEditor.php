<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Gameplay\InputBinding;
use GameEngine\Gameplay\InputMap;
use GameEngine\Input;
use GL\VectorGraphics\VGContext;
use RuntimeException;

/** @internal Edits the project's keyboard and gamepad bindings. */
final class InputMapEditor
{
    private const ROW = 30;
    private const CAPTURE_THRESHOLD = 0.55;

    private readonly InputMap $draft;
    private string $selected = 'move_forward';
    private int $firstAction = 0;
    private int $firstBinding = 0;
    private TextDialog|AnimationChoice|null $dialog = null;
    private ?string $capture = null;
    /** @var array<int, array<int, true>> */
    private array $heldControls = [];
    private string $controllerStatus = 'No recognized gamepad connected';
    private string $error = '';

    /** @param Closure(InputMap): void $apply */
    public function __construct(InputMap $map, private readonly Closure $apply)
    {
        $this->draft = clone $map;
    }

    public function update(Input $input, int $width, int $height): bool
    {
        if (!$input->isFocused()) {
            $this->heldControls = [];
            return false;
        }
        $gamepads = $input->gamepads();
        $connected = count($gamepads);
        $this->controllerStatus = match ($connected) {
            0 => 'No recognized gamepad connected',
            1 => '1 gamepad connected',
            default => $connected . ' gamepads connected',
        };
        if ($this->dialog !== null) {
            if ($this->dialog->update($input, $width, $height)) {
                $this->dialog = null;
            }
            return false;
        }

        [, $actions, $bindings, $rows, $buttons] = $this->layout($width, $height);
        $clicks = $input->mousePresses(GLFW_MOUSE_BUTTON_LEFT);
        if ($this->capture !== null) {
            $this->updateCapture($input, $gamepads, $clicks, $buttons['cancel'][0]);
            return false;
        }
        if ($input->wasPressed(GLFW_KEY_ESCAPE)) {
            return true;
        }

        [$x, $y] = $input->cursorPosition();
        $scroll = (int) round($input->scrollY() * 2);
        $actionNames = array_keys($this->draft->actions());
        $this->firstAction = self::scroll($this->firstAction, $scroll, $actions, $x, $y, count($actionNames), $rows);
        $this->firstBinding = self::scroll($this->firstBinding, $scroll, $bindings, $x, $y, count($this->bindings()), $rows);
        foreach ($clicks as [$x, $y]) {
            foreach ($buttons as $command => [$bounds]) {
                if (AnimationUi::hit($bounds, $x, $y)) {
                    return $this->command($command, $gamepads);
                }
            }
            if (AnimationUi::hit($actions, $x, $y)) {
                $index = $this->firstAction + (int) (($y - $actions[1]) / self::ROW);
                if (isset($actionNames[$index])) {
                    $this->select($actionNames[$index]);
                }
                return false;
            }
            if (AnimationUi::hit($bindings, $x, $y) && $x >= $bindings[0] + $bindings[2] - 75) {
                $index = $this->firstBinding + (int) (($y - $bindings[1]) / self::ROW);
                if (isset($this->bindings()[$index])) {
                    $this->draft->removeBinding($this->selected, $index);
                    $this->firstBinding = max(0, min($this->firstBinding, count($this->bindings()) - $rows));
                    $this->error = '';
                }
                return false;
            }
        }
        return false;
    }

    private function command(string $command, array $gamepads): bool
    {
        $this->error = '';
        switch ($command) {
            case 'apply':
                ($this->apply)($this->draft);
                return true;
            case 'cancel':
                return true;
            case 'add':
                $this->dialog = new TextDialog('New Input Action', 'Enter a name to use in PHP scripts', 'Add',
                    function (string $name): void {
                        $this->draft->addAction($name);
                        $this->select($name);
                        $this->firstAction = count($this->draft->actions()) - 1;
                    }, placeholder: 'Example jump');
                break;
            case 'reset':
                $builtIn = $this->draft->isBuiltIn($this->selected);
                $this->draft->removeOrResetAction($this->selected);
                $this->select($builtIn ? $this->selected : array_key_first($this->draft->actions()));
                if (!$builtIn) {
                    $this->firstAction = 0;
                }
                break;
            case 'key':
            case 'detect':
                $this->capture = $command;
                $this->heldControls = [];
                if ($command === 'detect') {
                    $this->detectGamepadBinding($gamepads);
                }
                break;
            case 'choose':
                $options = self::gamepadOptions();
                $this->dialog = new AnimationChoice('Gamepad - Xbox / PlayStation / Nintendo', array_column($options, 0),
                    fn (string $index) => $this->addBinding($options[(int) $index][1]));
                break;
        }
        return false;
    }

    private function updateCapture(Input $input, array $gamepads, array $clicks, array $cancel): void
    {
        if ($input->wasPressed(GLFW_KEY_ESCAPE)) {
            $this->capture = null;
            $this->error = '';
            return;
        }
        foreach ($clicks as [$x, $y]) {
            if (AnimationUi::hit($cancel, $x, $y)) {
                $this->capture = null;
                $this->error = '';
                return;
            }
        }
        try {
            $binding = null;
            if ($this->capture === 'key') {
                foreach ($input->keyPresses() as [$key]) {
                    if (in_array($key, [GLFW_KEY_F6, GLFW_KEY_F7, GLFW_KEY_F8], true)) {
                        throw new RuntimeException('F6, F7 and F8 control Play mode. Press another key.');
                    }
                    $binding = InputBinding::key($key);
                    break;
                }
            } else {
                $binding = $this->detectGamepadBinding($gamepads);
            }
            if ($binding !== null) {
                $this->capture = null;
                $this->addBinding($binding);
            }
        } catch (RuntimeException $exception) {
            $this->error = $exception->getMessage();
        }
    }

    private function detectGamepadBinding(array $gamepads): ?InputBinding
    {
        $held = [];
        $strongest = 0.0;
        $detected = null;
        foreach ($gamepads as $id => ['buttons' => $buttons, 'axes' => $axes]) {
            $held[$id] = [];
            foreach (self::gamepadOptions() as $index => [, $binding]) {
                $strength = $binding->gamepadStrength($buttons, $axes);
                if ($strength <= InputMap::DEADZONE) {
                    continue;
                }
                // Controls already held at the start of capture must return to neutral first.
                if (!isset($this->heldControls[$id]) || isset($this->heldControls[$id][$index])) {
                    $held[$id][$index] = true;
                } elseif ($strength >= self::CAPTURE_THRESHOLD && $strength > $strongest) {
                    $strongest = $strength;
                    $detected = $binding;
                }
            }
        }
        $this->heldControls = $held;
        return $detected;
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        [$panel, $actions, $bindings, $rows, $buttons] = $this->layout($width, $height);
        [$left, $top, $panelWidth, $panelHeight] = $panel;
        AnimationUi::rect($context, 0, 0, $width, $height, [3, 6, 11, 164]);
        AnimationUi::rect($context, $left, $top, $panelWidth, $panelHeight, AnimationUi::PANEL, 6);
        AnimationUi::text($context, 'Input Map', $left + 14, $top + 18, $panelWidth - 178);
        foreach ([[$actions, 'Actions'], [$bindings, 'Bindings']] as [[$x, $y, $w, $h], $heading]) {
            AnimationUi::text($context, $heading, $x + 2, $y - 19, $w, AnimationUi::MUTED);
            AnimationUi::rect($context, $x, $y, $w, $h, AnimationUi::BODY, 4);
        }
        if ($bindings[2] >= 320) {
            AnimationUi::text($context, 'Xbox / PlayStation / Nintendo', $bindings[0] + $bindings[2] - 236,
                $bindings[1] - 19, 236, AnimationUi::MUTED);
        }

        $names = array_keys($this->draft->actions());
        $first = max(0, min($this->firstAction, count($names) - $rows));
        foreach (array_slice($names, $first, $rows) as $row => $name) {
            AnimationUi::button($context, [$actions[0] + 1, $actions[1] + $row * self::ROW + 1, $actions[2] - 2, self::ROW - 2],
                $name, $name === $this->selected);
        }
        $items = $this->bindings();
        $first = max(0, min($this->firstBinding, count($items) - $rows));
        foreach (array_slice($items, $first, $rows) as $row => $binding) {
            $y = $bindings[1] + $row * self::ROW;
            AnimationUi::text($context, self::bindingLabel($binding), $bindings[0] + 8, $y + 10, $bindings[2] - 86);
            AnimationUi::button($context, [$bindings[0] + $bindings[2] - 75, $y + 2, 72, self::ROW - 4],
                'Remove', enabled: $this->capture === null);
        }
        if ($items === []) {
            AnimationUi::text($context, 'No bindings', $bindings[0] + 8, $bindings[1] + 10, $bindings[2] - 16, AnimationUi::MUTED);
        }
        foreach ($buttons as $command => [$bounds, $label]) {
            AnimationUi::button($context, $bounds, $label, $command === 'apply' || $command === $this->capture,
                $this->capture === null || $command === 'cancel' || $command === $this->capture);
        }

        $hint = $this->error !== '' ? $this->error : match ($this->capture) {
            'key' => 'Press a key. Esc cancels.',
            'detect' => 'Press a button, pull a trigger or move a stick. Esc cancels.',
            default => 'Apply to test in Play. Save Project to keep changes.',
        };
        AnimationUi::text($context, $hint, $left + 14, $top + $panelHeight - 37, $panelWidth - 28,
            $this->error !== '' ? AnimationUi::WARM : AnimationUi::TEXT);
        AnimationUi::text($context, $this->controllerStatus, $left + 14, $top + $panelHeight - 19, $panelWidth - 28, AnimationUi::MUTED);
        $this->dialog?->draw($context, $width, $height);
    }

    /** @return array{array, array, array, int, array<string, array{array, string}>} */
    private function layout(int $width, int $height): array
    {
        $panelWidth = min(820, max(1, $width - 24));
        $rows = max(1, min(12, max(count($this->draft->actions()), count($this->bindings())), intdiv(max(0, $height - 170), self::ROW)));
        $listHeight = $rows * self::ROW;
        $panelHeight = 150 + $listHeight;
        $left = intdiv($width - $panelWidth, 2);
        $top = max(0, intdiv($height - $panelHeight, 2));
        $actionWidth = min(214, intdiv($panelWidth, 3));
        $bindX = $left + $actionWidth + 20;
        $bindWidth = $panelWidth - $actionWidth - 32;
        $addWidth = intdiv($bindWidth - 8, 3);
        $controls = $top + 70 + $listHeight + 6;
        $actionButtonWidth = intdiv($actionWidth - 4, 2);
        $reset = $this->draft->isBuiltIn($this->selected) ? 'Reset' : 'Delete';
        return [
            [$left, $top, $panelWidth, $panelHeight],
            [$left + 12, $top + 70, $actionWidth, $listHeight],
            [$bindX, $top + 70, $bindWidth, $listHeight],
            $rows,
            [
                'apply' => [[$left + $panelWidth - 164, $top + 10, 72, 26], 'Apply'],
                'cancel' => [[$left + $panelWidth - 86, $top + 10, 74, 26], 'Cancel'],
                'add' => [[$left + 12, $controls, $actionButtonWidth, 26], '+ Action'],
                'reset' => [[$left + 16 + $actionButtonWidth, $controls, $actionButtonWidth, 26], $reset],
                'key' => [[$bindX, $controls, $addWidth, 26], 'Add Key'],
                'detect' => [[$bindX + $addWidth + 4, $controls, $addWidth, 26], 'Detect Pad'],
                'choose' => [[$bindX + 2 * ($addWidth + 4), $controls, $addWidth, 26], 'Choose Pad'],
            ],
        ];
    }

    /** @return list<InputBinding> */
    private function bindings(): array
    {
        return $this->draft->actions()[$this->selected];
    }

    private function select(string $name): void
    {
        $this->selected = $name;
        $this->error = '';
        $this->firstBinding = 0;
    }

    private function addBinding(InputBinding $binding): void
    {
        $this->draft->addBinding($this->selected, $binding);
        $this->firstBinding = count($this->bindings()) - 1;
        $this->error = '';
    }

    private static function scroll(int $first, int $distance, array $bounds, float $x, float $y, int $count, int $rows): int
    {
        if (AnimationUi::hit($bounds, $x, $y)) {
            $first -= $distance;
        }
        return max(0, min($first, $count - $rows));
    }

    private static function bindingLabel(InputBinding $binding): string
    {
        if ($binding->type === 'key') {
            return 'Key - ' . InputBinding::keyNames()[$binding->code];
        }
        foreach (self::gamepadOptions() as [$label, $option]) {
            if ($option->record() === $binding->record()) {
                return 'Pad - ' . $label;
            }
        }
        return 'Gamepad';
    }

    /** @return list<array{string, InputBinding}> */
    private static function gamepadOptions(): array
    {
        static $options = null;
        if ($options !== null) {
            return $options;
        }
        $options = [];
        $buttons = [
            GLFW_GAMEPAD_BUTTON_A => 'Face Down - A / Cross / B',
            GLFW_GAMEPAD_BUTTON_B => 'Face Right - B / Circle / A',
            GLFW_GAMEPAD_BUTTON_X => 'Face Left - X / Square / Y',
            GLFW_GAMEPAD_BUTTON_Y => 'Face Up - Y / Triangle / X',
            GLFW_GAMEPAD_BUTTON_LEFT_BUMPER => 'Left Shoulder - LB / L1 / L',
            GLFW_GAMEPAD_BUTTON_RIGHT_BUMPER => 'Right Shoulder - RB / R1 / R',
            GLFW_GAMEPAD_BUTTON_BACK => 'View / Share or Create / Minus',
            GLFW_GAMEPAD_BUTTON_START => 'Menu / Options / Plus',
            GLFW_GAMEPAD_BUTTON_GUIDE => 'Xbox / PS / Home',
            GLFW_GAMEPAD_BUTTON_LEFT_THUMB => 'Left Stick Click',
            GLFW_GAMEPAD_BUTTON_RIGHT_THUMB => 'Right Stick Click',
            GLFW_GAMEPAD_BUTTON_DPAD_UP => 'D-pad Up',
            GLFW_GAMEPAD_BUTTON_DPAD_DOWN => 'D-pad Down',
            GLFW_GAMEPAD_BUTTON_DPAD_LEFT => 'D-pad Left',
            GLFW_GAMEPAD_BUTTON_DPAD_RIGHT => 'D-pad Right',
        ];
        foreach ($buttons as $code => $label) {
            $options[] = [$label, InputBinding::button($code)];
        }
        $sticks = [
            GLFW_GAMEPAD_AXIS_LEFT_X => ['Left Stick Left', 'Left Stick Right'],
            GLFW_GAMEPAD_AXIS_LEFT_Y => ['Left Stick Up', 'Left Stick Down'],
            GLFW_GAMEPAD_AXIS_RIGHT_X => ['Right Stick Left', 'Right Stick Right'],
            GLFW_GAMEPAD_AXIS_RIGHT_Y => ['Right Stick Up', 'Right Stick Down'],
        ];
        foreach ($sticks as $code => [$negative, $positive]) {
            $options[] = [$negative, InputBinding::axis($code, -1)];
            $options[] = [$positive, InputBinding::axis($code)];
        }
        $options[] = ['Left Trigger - LT / L2 / ZL', InputBinding::axis(GLFW_GAMEPAD_AXIS_LEFT_TRIGGER)];
        $options[] = ['Right Trigger - RT / R2 / ZR', InputBinding::axis(GLFW_GAMEPAD_AXIS_RIGHT_TRIGGER)];
        return $options;
    }
}
