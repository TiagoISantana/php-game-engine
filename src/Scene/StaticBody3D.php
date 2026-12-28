<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use InvalidArgumentException;

/** A collider that the physics solver treats as immovable. */
final class StaticBody3D extends PhysicsBody3D
{
    public function __construct(
        ?Mesh $mesh = null,
        string $name = 'StaticBody3D',
        public readonly ?Mesh $collisionMesh = null,
        public CollisionShape $collisionShape = CollisionShape::Box,
    ) {
        if ($collisionShape === CollisionShape::Mesh && $mesh === null && $collisionMesh === null) {
            throw new InvalidArgumentException('Mesh collision needs a mesh resource.');
        }
        parent::__construct($mesh, $name);
    }

    public function collisionSource(): ?Mesh
    {
        return $this->collisionMesh ?? $this->mesh;
    }

    public function collisionBounds(): Bounds3D
    {
        if ($this->collisionMesh === null) {
            return parent::collisionBounds();
        }
        // Imported flat surfaces still need thickness in box mode.
        return $this->boundsForCollisionMesh($this->collisionMesh, $this->collisionShape === CollisionShape::Box);
    }
}
