<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

/** @internal The editor's perspective and orthographic views. */
enum ViewportKind: string
{
    case Perspective = 'Perspective';
    case Top = 'Top';
    case Front = 'Front';
    case Right = 'Right';

    public function gridNormalAxis(): int
    {
        return match ($this) {
            self::Perspective, self::Top => 1,
            self::Front => 2,
            self::Right => 0,
        };
    }
}
