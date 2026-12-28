<?php

declare(strict_types=1);

namespace GameEngine\Animation;

use Closure;
use GL\Math\Vec3;
use InvalidArgumentException;

/** Interpolates numbers or vectors over game time. */
final class Tween
{
    private bool $finished = false;
    private float $elapsed = 0.0;
    private readonly float|Vec3 $from;
    private readonly float|Vec3 $to;
    private readonly Closure $apply;
    private readonly ?Closure $complete;

    /** @param callable(float|Vec3): void $apply @param (callable(): void)|null $complete */
    public function __construct(float|Vec3 $from, float|Vec3 $to, private readonly float $duration, callable $apply,
        private readonly TweenEase $ease = TweenEase::Linear, ?callable $complete = null,
    ) {
        if (($from instanceof Vec3) !== ($to instanceof Vec3) || !is_finite($duration) || $duration <= 0.0) {
            throw new InvalidArgumentException('A tween needs matching endpoint types and a positive duration.');
        }
        foreach ([$from, $to] as $value) {
            $components = $value instanceof Vec3 ? [$value->x, $value->y, $value->z] : [$value];
            foreach ($components as $component) {
                if (!is_finite($component)) {
                    throw new InvalidArgumentException('Tween endpoints must be finite.');
                }
            }
        }
        $this->from = $from instanceof Vec3 ? $from->copy() : $from;
        $this->to = $to instanceof Vec3 ? $to->copy() : $to;
        $this->apply = Closure::fromCallable($apply);
        $this->complete = $complete === null ? null : Closure::fromCallable($complete);
    }

    public function finished(): bool
    {
        return $this->finished;
    }

    public function cancel(): void
    {
        $this->finished = true;
    }

    public function advance(float $delta): void
    {
        if ($this->finished || !is_finite($delta) || $delta <= 0.0) {
            return;
        }
        $this->elapsed = min($this->duration, $this->elapsed + $delta);
        $weight = $this->ease->weight($this->elapsed / $this->duration);
        $from = $this->from;
        $to = $this->to;
        ($this->apply)($from * (1.0 - $weight) + $to * $weight);
        if (!$this->finished && $this->elapsed >= $this->duration) {
            $this->finished = true;
            if ($this->complete !== null) {
                ($this->complete)();
            }
        }
    }
}
