<?php

declare(strict_types=1);

namespace GameEngine\Animation;

enum TweenEase
{
    case Linear;
    case EaseIn;
    case EaseOut;
    case EaseInOut;

    public function weight(float $fraction): float
    {
        return match ($this) {
            self::Linear => $fraction,
            self::EaseIn => $fraction * $fraction,
            self::EaseOut => 1.0 - (1.0 - $fraction) ** 2,
            self::EaseInOut => $fraction * $fraction * (3.0 - 2.0 * $fraction),
        };
    }
}
