<?php

declare(strict_types=1);

namespace GameEngine\Scene;

enum CameraEffect: string
{
    case Normal = 'normal';
    case BlackAndWhite = 'black_and_white';
    case Sepia = 'sepia';
    case StaticNoise = 'static';
    case Swirl = 'swirl';
    case Psx = 'psx';

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Normal',
            self::BlackAndWhite => 'Black and White',
            self::Sepia => 'Sepia',
            self::StaticNoise => 'Static',
            self::Swirl => 'Swirl',
            self::Psx => 'PSX',
        };
    }
}
