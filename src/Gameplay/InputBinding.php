<?php

declare(strict_types=1);

namespace GameEngine\Gameplay;

use RuntimeException;

/** A key, a standardized GLFW button, or one direction of a gamepad axis. */
final class InputBinding
{
    private function __construct(
        public readonly string $type,
        public readonly int $code,
        public readonly int $direction = 1,
    ) {
    }

    public static function key(int $code): self
    {
        if (!isset(self::keyNames()[$code])) {
            throw new RuntimeException('Unknown keyboard key.');
        }
        return new self('key', $code);
    }

    public static function button(int $code): self
    {
        if ($code < 0 || $code > GLFW_GAMEPAD_BUTTON_LAST) {
            throw new RuntimeException('Unknown gamepad button.');
        }
        return new self('button', $code);
    }

    public static function axis(int $code, int $direction = 1): self
    {
        if ($code < 0 || $code > GLFW_GAMEPAD_AXIS_LAST || !in_array($direction, [-1, 1], true)
            || ($code >= GLFW_GAMEPAD_AXIS_LEFT_TRIGGER && $direction !== 1)) {
            throw new RuntimeException('Unknown gamepad axis direction.');
        }
        return new self('axis', $code, $direction);
    }

    /** @return array{type: string, code: int, direction?: int} */
    public function record(): array
    {
        $record = ['type' => $this->type, 'code' => $this->code];
        if ($this->type === 'axis') {
            $record['direction'] = $this->direction;
        }
        return $record;
    }

    public static function fromRecord(mixed $record): self
    {
        if (!is_array($record) || !is_int($record['code'] ?? null)) {
            throw new RuntimeException('Invalid input binding.');
        }
        return match ($record['type'] ?? null) {
            'key' => self::key($record['code']),
            'button' => self::button($record['code']),
            'axis' => is_int($record['direction'] ?? null)
                ? self::axis($record['code'], $record['direction'])
                : throw new RuntimeException('Invalid input axis direction.'),
            default => throw new RuntimeException('Unknown input binding type.'),
        };
    }

    /** @return array<int, string> */
    public static function keyNames(): array
    {
        static $names = null;
        if ($names === null) {
            $names = [];
            foreach (get_defined_constants(true)['glfw'] as $constant => $code) {
                if (str_starts_with($constant, 'GLFW_KEY_') && $constant !== 'GLFW_KEY_LAST' && $code >= 0) {
                    $name = str_replace(['KP_', '_'], ['NUMPAD ', ' '], substr($constant, 9));
                    $names[$code] = ucwords(strtolower($name));
                }
            }
        }
        return $names;
    }

    /** Gamepad strength before applying a deadzone. */
    public function gamepadStrength(array $buttons, array $axes): float
    {
        if ($this->type === 'button') {
            return (int) ($buttons[$this->code] ?? GLFW_RELEASE) === GLFW_PRESS ? 1.0 : 0.0;
        }
        if ($this->type !== 'axis' || !isset($axes[$this->code])) {
            return 0.0;
        }
        $value = $axes[$this->code];
        $strength = $this->code >= GLFW_GAMEPAD_AXIS_LEFT_TRIGGER ? ($value + 1.0) / 2.0 : $value * $this->direction;
        return max(0.0, min(1.0, $strength));
    }
}
