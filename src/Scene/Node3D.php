<?php

declare(strict_types=1);

namespace GameEngine\Scene;

/** A transform node that can group children without drawing a mesh. */
final class Node3D extends Entity
{
    public function __construct(string $name = 'Node3D')
    {
        parent::__construct(null, $name);
    }
}
