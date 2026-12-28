<?php

declare(strict_types=1);

namespace GameEngine\Scene;

/** A solid node with a box collider by default. */
abstract class PhysicsBody3D extends CollisionObject3D
{
    private ?Bounds3D $cachedBounds = null;
    private ?Mesh $boundsMesh = null;
    private int $boundsRevision = -1;
    private bool $paddedBounds = false;

    public function collisionBounds(): Bounds3D
    {
        return $this->boundsForCollisionMesh($this->mesh);
    }

    protected function boundsForCollisionMesh(?Mesh $mesh, bool $padFlat = false): Bounds3D
    {
        $revision = $this->transformRevision();
        if ($revision !== $this->boundsRevision || $mesh !== $this->boundsMesh || $padFlat !== $this->paddedBounds) {
            $bounds = $mesh === null ? Bounds3D::forNode($this) : Bounds3D::forMesh($mesh, $this->modelMatrix());
            if ($padFlat) {
                foreach (Bounds3D::AXES as $axis) {
                    if ($bounds->minimum->{$axis} === $bounds->maximum->{$axis}) {
                        $bounds->minimum->{$axis} = $bounds->minimum->{$axis} - 0.0005;
                        $bounds->maximum->{$axis} = $bounds->maximum->{$axis} + 0.0005;
                    }
                }
            }
            $this->cachedBounds = $bounds;
            $this->boundsMesh = $mesh;
            $this->boundsRevision = $revision;
            $this->paddedBounds = $padFlat;
        }
        return new Bounds3D($this->cachedBounds->minimum->copy(), $this->cachedBounds->maximum->copy());
    }
}
