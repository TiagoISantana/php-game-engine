<?php

declare(strict_types=1);

namespace GameEngine\Scene;

/** A solid or trigger with collision layers and a scan mask. */
abstract class CollisionObject3D extends Entity
{
    public const ALL_LAYERS = 0xffffffff;

    public int $collisionLayer = 1;
    public int $collisionMask = 1;

    public function scans(self $other): bool
    {
        return ($this->collisionMask & $other->collisionLayer) !== 0;
    }
}
