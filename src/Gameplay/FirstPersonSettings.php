<?php

declare(strict_types=1);

namespace GameEngine\Gameplay;

use InvalidArgumentException;

/** Settings for a scene that supplies its own first-person controller. */
final class FirstPersonSettings
{
    public function __construct(
        public readonly bool $enabled = true,
        public readonly bool $jumpEnabled = false,
        public readonly bool $moveParentBody = false,
        public readonly float $speed = 3.0,
        public readonly float $sensitivity = 1.0,
    ) {
        if (!is_finite($speed) || !is_finite($sensitivity) || $speed <= 0.0 || $sensitivity <= 0.0) {
            throw new InvalidArgumentException('Movement speed and mouse sensitivity must be positive and finite.');
        }
    }

    public static function fromRecord(array $record): self
    {
        foreach (['enabled', 'jumpEnabled', 'moveParentBody'] as $key) {
            if (isset($record[$key]) && !is_bool($record[$key])) {
                throw new InvalidArgumentException('Invalid first-person toggle.');
            }
        }
        foreach (['speed', 'sensitivity'] as $key) {
            if (isset($record[$key]) && !is_float($record[$key]) && !is_int($record[$key])) {
                throw new InvalidArgumentException('Invalid first-person numeric setting.');
            }
        }
        return new self($record['enabled'] ?? true, $record['jumpEnabled'] ?? false, $record['moveParentBody'] ?? false,
            $record['speed'] ?? 3.0, $record['sensitivity'] ?? 1.0);
    }

    public function record(): array
    {
        return get_object_vars($this);
    }
}
