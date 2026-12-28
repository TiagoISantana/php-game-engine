<?php

declare(strict_types=1);

namespace GameEngine\Physics;

use GameEngine\Scene\CollisionObject3D;
use GL\Math\Vec3;

/** A hit along a ray or a swept box's center path. */
final class PhysicsHit
{
    public function __construct(
        public readonly CollisionObject3D $collider,
        public readonly float $fraction,
        public readonly Vec3 $position,
        public readonly Vec3 $normal,
    ) {
    }
}
