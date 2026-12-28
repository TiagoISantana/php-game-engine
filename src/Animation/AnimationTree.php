<?php

declare(strict_types=1);

namespace GameEngine\Animation;

use GameEngine\Scene\Entity;
use GameEngine\Scene\Scene;
use InvalidArgumentException;

/** An AnimationPlayer driver with directed transitions and one-dimensional blend states. */
final class AnimationTree extends Entity
{
    public bool $enabled = true;
    public float $blendPosition = 0.0;
    private string $playerPath = 'AnimationPlayer';
    private ?string $initial = null;
    /** @var array<string, string|list<array{float, string}>> */
    private array $states = [];
    private array $transitions = [];
    /** @var array<string, array{float, float}> */
    private array $layout = [];
    private ?string $state = null;
    private float $time = 0.0;
    private float $fadeDuration = 0.0;
    private array $previousPose = [];
    private array $pose = [];
    private array $rest = [];

    public function __construct(string $name = 'AnimationTree')
    {
        parent::__construct(null, $name);
    }

    public function configure(array $record): void
    {
        if (!is_string($record['player'] ?? null) || !is_array($record['states'] ?? null) || !is_array($record['transitions'] ?? null)
            || (isset($record['initial']) && !is_string($record['initial'])) || !is_bool($record['enabled'] ?? true)) {
            throw new InvalidArgumentException('Tree configuration needs a player, states, and transitions.');
        }
        $states = $record['states'];
        foreach ($states as $state) {
            if (is_string($state) && trim($state) !== '') {
                continue;
            }
            if (!is_array($state) || !array_is_list($state) || $state === []) {
                throw new InvalidArgumentException('A state needs a clip name or a list of blend points.');
            }
            $last = -INF;
            foreach ($state as $point) {
                if (!is_array($point) || !array_is_list($point) || count($point) !== 2 || !self::number($point[0])
                    || $point[0] <= $last || !is_string($point[1]) || $point[1] === '') {
                    throw new InvalidArgumentException('Blend points need increasing coordinates and clip names.');
                }
                $last = $point[0];
            }
        }
        $initial = $record['initial'] ?? null;
        $blendPosition = $record['blendPosition'] ?? 0.0;
        if (($initial !== null && !isset($states[$initial])) || !self::number($blendPosition)) {
            throw new InvalidArgumentException('Initial state and blend position must be valid.');
        }
        foreach ($record['transitions'] as $edge) {
            if (!is_array($edge) || !is_string($edge['from'] ?? null) || !isset($states[$edge['from']])
                || !is_string($edge['to'] ?? null) || !isset($states[$edge['to']])
                || !self::number($edge['duration'] ?? null) || $edge['duration'] < 0.0
                || (isset($edge['event']) && !is_string($edge['event']))) {
                throw new InvalidArgumentException('A transition needs valid from/to states and a nonnegative duration.');
            }
        }
        $layout = $record['layout'] ?? [];
        if (!is_array($layout)) {
            throw new InvalidArgumentException('Graph layout must map state names to positions.');
        }
        foreach ($layout as $name => $position) {
            if (!isset($states[$name]) || !is_array($position) || !array_is_list($position) || count($position) !== 2
                || !self::number($position[0]) || !self::number($position[1])) {
                throw new InvalidArgumentException('A graph position needs a state and two finite coordinates.');
            }
        }
        $this->playerPath = $record['player'];
        $this->initial = $initial;
        $this->states = $states;
        $this->transitions = $record['transitions'];
        $this->layout = $layout;
        $this->enabled = $record['enabled'] ?? true;
        $this->blendPosition = $blendPosition;
        $this->reset();
    }

    public function definition(): array
    {
        $record = ['player' => $this->playerPath, 'initial' => $this->initial, 'states' => $this->states,
            'transitions' => $this->transitions, 'enabled' => $this->enabled, 'blendPosition' => $this->blendPosition];
        if ($this->layout !== []) {
            $record['layout'] = $this->layout;
        }
        return $record;
    }

    public function state(): ?string
    {
        return $this->state ?? $this->initial;
    }

    public function travel(string $destination): bool
    {
        foreach ($this->transitions as $edge) {
            if ($edge['from'] === $this->state() && $edge['to'] === $destination) {
                $this->transition($edge);
                return true;
            }
        }
        return false;
    }

    public function trigger(string $event): bool
    {
        foreach ($this->transitions as $edge) {
            if ($edge['from'] === $this->state() && ($edge['event'] ?? null) === $event) {
                $this->transition($edge);
                return true;
            }
        }
        return false;
    }

    /** @internal Plays a specific edge, including parallel edges with the same destination. */
    public function travelTransition(int|string $index): bool
    {
        $edge = $this->transitions[$index] ?? null;
        if ($edge === null || $edge['from'] !== $this->state()) {
            return false;
        }
        $this->transition($edge);
        return true;
    }

    /** @internal */
    public function isFading(): bool
    {
        return $this->previousPose !== [] && $this->fadeDuration > 0.0 && $this->time < $this->fadeDuration;
    }

    private function transition(array $edge): void
    {
        $this->state = $edge['to'];
        $this->time = 0.0;
        $this->fadeDuration = $edge['duration'];
        $this->previousPose = $this->pose;
        $this->emitSignal('state_changed', $edge['from'], $edge['to']);
    }

    /** @internal */
    public function player(Scene $scene): ?AnimationPlayer
    {
        if (!$this->enabled || $this->state() === null) {
            return null;
        }
        $player = $scene->findNode($this->playerPath, $this->parent());
        return $player instanceof AnimationPlayer ? $player : null;
    }

    /** @internal */
    public function advance(Scene $scene, AnimationPlayer $player, float $deltaTime): void
    {
        $this->sampleAt($scene, $player, $this->time + $deltaTime * $player->speed);
        if (!$this->isFading()) {
            $this->previousPose = [];
        }
    }

    /** @internal Samples at an absolute state time and keeps the fade source available for seeking. */
    public function sampleAt(Scene $scene, AnimationPlayer $player, float $time, bool $showEndFrame = false): void
    {
        $this->time = $time;
        $root = $player->parent();
        $state = $this->states[$this->state()];
        if (is_string($state)) {
            $target = $this->sampleClip($player, $state, $showEndFrame);
        } else {
            $a = $b = $state[0];
            foreach ($state as $point) {
                $b = $point;
                if ($point[0] >= $this->blendPosition) {
                    break;
                }
                $a = $point;
            }
            $weight = $b[0] > $a[0] ? ($this->blendPosition - $a[0]) / ($b[0] - $a[0]) : 0.0;
            $left = $this->sampleClip($player, $a[1], $showEndFrame);
            $right = $this->sampleClip($player, $b[1], $showEndFrame);
            $this->captureRest($scene, $root, $left + $right);
            $target = AnimationClip::blend($left, $right, $weight, $this->rest);
        }
        $this->captureRest($scene, $root, $target);
        if ($this->previousPose !== []) {
            $weight = $this->fadeDuration > 0.0 ? min(1.0, $this->time / $this->fadeDuration) : 1.0;
            $target = AnimationClip::blend($this->previousPose, $target, $weight, $this->rest);
        }
        $this->pose = $target;
        AnimationClip::apply($scene, $root, $target);
    }

    private function sampleClip(AnimationPlayer $player, string $name, bool $showEndFrame): array
    {
        $clip = $player->clip($name);
        if ($showEndFrame && abs($this->time - $clip->duration) <= 4 * PHP_FLOAT_EPSILON * $clip->duration) {
            return $clip->sample($clip->duration, wrap: false);
        }
        return $clip->sample($this->time);
    }

    private function captureRest(Scene $scene, ?Entity $root, array $pose): void
    {
        foreach (array_diff_key($pose, $this->rest) as $key => [$path, $property]) {
            $node = $scene->findNode($path, $root);
            if ($node !== null) {
                $this->rest[$key] = [$path, $property, $property === 'rotation'
                    ? AnimationClip::rotation($node->rotation) : $node->{$property}->copy()];
            }
        }
    }

    private static function number(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite($value);
    }

    private function reset(): void
    {
        $this->state = null;
        $this->time = $this->fadeDuration = 0.0;
        $this->previousPose = $this->pose = $this->rest = [];
    }

    public function __clone(): void
    {
        parent::__clone();
        $this->reset();
    }
}
