<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use GL\Math\Vec3;

/** A solid box with simulated linear velocity in world space. */
final class RigidBody3D extends PhysicsBody3D
{
    public float $mass = 1.0;
    public float $gravityScale = 1.0;
    public float $bounce = 0.0;
    public Vec3 $linearVelocity;

    public function __construct(?Mesh $mesh = null, string $name = 'RigidBody3D')
    {
        parent::__construct($mesh, $name);
        $this->linearVelocity = new Vec3(0, 0, 0);
    }

    public function __clone(): void
    {
        parent::__clone();
        $this->linearVelocity = $this->linearVelocity->copy();
    }
}
