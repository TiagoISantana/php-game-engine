<?php

declare(strict_types=1);

namespace GameEngine\Scene;

enum CollisionShape: string
{
    case Box = 'box';
    case Mesh = 'mesh';
}
