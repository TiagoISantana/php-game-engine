<?php

declare(strict_types=1);

namespace GameEngine\Animation;

use GameEngine\Scene\Entity;
use GameEngine\Scene\Scene;
use InvalidArgumentException;

/** Picks and plays a clip relative to the player's parent. */
final class AnimationPlayer extends Entity
{
    /** @var array<string, AnimationClip> */
    private array $clips = [];
    public ?string $autoplay = null;
    public float $speed = 1.0;
    /** Minimum seconds between pose samples for cosmetic looping clips. */
    public float $loopPoseInterval = 0.0;
    private ?string $playing = null;
    private float $time = 0.0;
    private float $elapsedSincePose = INF;

    public function __construct(string $name = 'AnimationPlayer')
    {
        parent::__construct(null, $name);
    }

    public function configure(array $record): void
    {
        if (!is_array($record['clips'] ?? null) || (isset($record['autoplay']) && !is_string($record['autoplay']))) {
            throw new InvalidArgumentException('AnimationPlayer needs a clips object and an optional autoplay name.');
        }
        $clips = [];
        foreach ($record['clips'] as $name => $clip) {
            if (!is_array($clip) || trim((string) $name) === '') {
                throw new InvalidArgumentException('Every clip needs a name and a definition.');
            }
            $clips[$name] = AnimationClip::fromRecord($clip);
        }
        $autoplay = $record['autoplay'] ?? null;
        if ($autoplay !== null && !isset($clips[$autoplay])) {
            throw new InvalidArgumentException('Autoplay must name a clip.');
        }
        $speed = $record['speed'] ?? $this->speed;
        $poseInterval = $record['loopPoseInterval'] ?? $this->loopPoseInterval;
        foreach ([$speed, $poseInterval] as $rate) {
            if ((!is_int($rate) && !is_float($rate)) || !is_finite($rate)) {
                throw new InvalidArgumentException('Animation playback settings need finite numbers.');
            }
        }
        $this->clips = $clips;
        $this->autoplay = $autoplay;
        $this->speed = $speed;
        $this->loopPoseInterval = $poseInterval;
        $this->playing = null;
        $this->autoplayPending = true;
    }

    public function definition(): array
    {
        return ['autoplay' => $this->autoplay, 'clips' => array_map(get_object_vars(...), $this->clips),
            'speed' => $this->speed, 'loopPoseInterval' => $this->loopPoseInterval];
    }

    public function clip(string $name): AnimationClip
    {
        return $this->clips[$name] ?? throw new InvalidArgumentException('Unknown animation ' . $name . '.');
    }

    public function addClip(string $name, AnimationClip $clip): void
    {
        $this->clips[$name] = $clip;
    }

    public function play(string $name): void
    {
        $this->clip($name);
        $this->playing = $name;
        $this->time = 0.0;
        $this->elapsedSincePose = INF;
    }

    public function stop(): void
    {
        $this->playing = null;
        $this->autoplayPending = false;
    }

    private bool $autoplayPending = true;

    /** @internal */
    public function advance(Scene $scene, float $deltaTime): void
    {
        if ($this->autoplayPending) {
            $this->autoplayPending = false;
            if ($this->playing === null && $this->autoplay !== null) {
                $this->play($this->autoplay);
            }
        }
        if ($this->playing === null) {
            return;
        }
        $name = $this->playing;
        $clip = $this->clip($name);
        $this->time += $deltaTime * $this->speed;
        $this->elapsedSincePose += $deltaTime;
        if ($clip->loop && $this->elapsedSincePose < $this->loopPoseInterval) {
            return;
        }
        $this->elapsedSincePose = 0.0;
        AnimationClip::apply($scene, $this->parent(), $clip->sample($this->time));
        if (!$clip->loop && $this->time >= $clip->duration) {
            $this->playing = null;
            $this->emitSignal('animation_finished', $name);
        }
    }

    public function __clone(): void
    {
        parent::__clone();
        $this->playing = null;
        $this->time = 0.0;
        $this->autoplayPending = true;
    }
}
