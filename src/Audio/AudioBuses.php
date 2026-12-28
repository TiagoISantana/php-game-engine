<?php

declare(strict_types=1);

namespace GameEngine\Audio;

use RuntimeException;

/** Project mixer channels and their routes to Master. */
final class AudioBuses
{
    public const MASTER = 'Master';
    public const MIN_DB = -80.0;
    public const MAX_DB = 12.0;

    /** @var array<string, array{volumeDb: float, mute: bool, solo: bool, send: ?string}> */
    private array $buses = [self::MASTER => ['volumeDb' => 0.0, 'mute' => false, 'solo' => false, 'send' => null]];

    public static function fromRecord(mixed $record): self
    {
        if (!is_array($record) || !isset($record[self::MASTER])) {
            throw new RuntimeException('Audio buses need a Master channel.');
        }
        $buses = new self();
        $next = [];
        foreach ($record as $name => $bus) {
            self::validateName($name);
            if (!is_array($bus) || !is_bool($bus['mute'] ?? false) || !is_bool($bus['solo'] ?? false)) {
                throw new RuntimeException('Invalid audio bus settings.');
            }
            $volume = $bus['volumeDb'] ?? 0.0;
            $send = $bus['send'] ?? ($name === self::MASTER ? null : self::MASTER);
            if ((!is_int($volume) && !is_float($volume)) || ($send !== null && !is_string($send))
                || ($name === self::MASTER && $send !== null)) {
                throw new RuntimeException('Invalid audio bus level or routing.');
            }
            self::checkVolume($volume);
            $next[$name] = ['volumeDb' => (float) $volume, 'mute' => $bus['mute'] ?? false, 'solo' => $bus['solo'] ?? false, 'send' => $send];
        }
        self::validateRoutes($next);
        $buses->buses = [self::MASTER => $next[self::MASTER]] + $next;
        return $buses;
    }

    public function definition(): array
    {
        return $this->buses;
    }

    public function has(string $name): bool
    {
        return isset($this->buses[$name]);
    }

    public function add(string $name): void
    {
        self::validateName($name);
        if ($this->has($name)) {
            throw new RuntimeException('An audio bus already uses that name.');
        }
        $this->buses[$name] = ['volumeDb' => 0.0, 'mute' => false, 'solo' => false, 'send' => self::MASTER];
    }

    public function remove(string $name): void
    {
        $bus = $this->bus($name);
        if ($name === self::MASTER) {
            throw new RuntimeException('Master is the output bus.');
        }
        unset($this->buses[$name]);
        foreach ($this->buses as $child => $settings) {
            if ($settings['send'] === $name) {
                $this->buses[$child]['send'] = $bus['send'];
            }
        }
    }

    public function route(string $name, string $to): void
    {
        $this->bus($name);
        if ($name === self::MASTER) {
            throw new RuntimeException('Master is the output bus.');
        }
        $next = $this->buses;
        $next[$name]['send'] = $to;
        self::validateRoutes($next);
        $this->buses = $next;
    }

    public function setVolumeDb(string $name, float $value): void
    {
        $this->bus($name);
        self::checkVolume($value);
        $this->buses[$name]['volumeDb'] = $value;
    }

    public function mute(string $name, bool $muted = true): void
    {
        $this->bus($name);
        $this->buses[$name]['mute'] = $muted;
    }

    public function solo(string $name, bool $solo = true): void
    {
        $this->bus($name);
        $this->buses[$name]['solo'] = $solo;
    }

    /** @return array<string, float> Gain at Master for a source assigned to each bus. */
    public function gains(): array
    {
        $hasSolo = in_array(true, array_column($this->buses, 'solo'), true);
        $gains = [];
        foreach (array_keys($this->buses) as $name) {
            $gain = 1.0;
            $audible = !$hasSolo;
            for ($current = $name; $current !== null; $current = $bus['send']) {
                $bus = $this->buses[$current];
                $gain *= $bus['mute'] ? 0.0 : self::gain($bus['volumeDb']);
                $audible = $audible || $bus['solo'];
            }
            $gains[$name] = $audible ? $gain : 0.0;
        }
        return $gains;
    }

    public static function gain(float $decibels): float
    {
        return $decibels <= self::MIN_DB ? 0.0 : 10.0 ** ($decibels / 20.0);
    }

    private function bus(string $name): array
    {
        return $this->buses[$name] ?? throw new RuntimeException('Unknown audio bus ' . $name . '.');
    }

    private static function validateName(string|int $name): void
    {
        if (!is_string($name) || trim($name) === '' || trim($name) !== $name || is_numeric($name) || preg_match('/[\x00-\x1F]/', $name)) {
            throw new RuntimeException('Enter a nonempty audio bus name.');
        }
    }

    private static function checkVolume(float $volume): void
    {
        if (!is_finite($volume) || $volume < self::MIN_DB || $volume > self::MAX_DB) {
            throw new RuntimeException('Volume must be from -80 to 12 dB.');
        }
    }

    private static function validateRoutes(array $buses): void
    {
        foreach (array_keys($buses) as $name) {
            $visited = [];
            for ($current = $name; $current !== self::MASTER; $current = $buses[$current]['send']) {
                if ($current === null || !isset($buses[$current])) {
                    throw new RuntimeException('Choose an existing output bus.');
                }
                if (isset($visited[$current])) {
                    throw new RuntimeException('Audio bus routing would create a loop.');
                }
                $visited[$current] = true;
            }
        }
    }
}
