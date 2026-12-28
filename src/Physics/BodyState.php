<?php

declare(strict_types=1);

namespace GameEngine\Physics;

use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\PhysicsBody3D;
use GL\Math\Vec3;

/** @internal A solid body's world-space state during a physics tick. */
final class BodyState
{
    public function __construct(
        public readonly PhysicsBody3D $body,
        public Bounds3D $bounds,
        public Vec3 $position,
        public Vec3 $velocity,
        public readonly float $inverseMass,
        public readonly float $bounce,
        public readonly ?TriangleCollider $triangles = null,
    ) {
    }

    public function move(Vec3 $offset): void
    {
        $this->position = $this->position + $offset;
        $this->bounds = $this->bounds->translated($offset);
    }
}
