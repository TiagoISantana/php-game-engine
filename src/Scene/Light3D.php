<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use GL\Math\Vec3;
use GL\Math\Vec4;

final class Light3D extends Entity
{
    public float $energy = 2.0;
    public float $red = 1.0;
    public float $green = 1.0;
    public float $blue = 1.0;
    public float $range = 8.0;
    public bool $limitToLightingVolume = false;
    /** Outer cone half angle in degrees. */
    public float $spotAngle = 35.0;

    public function __construct(public readonly LightKind $kind, ?string $name = null)
    {
        parent::__construct(null, $name ?? $kind->value);
    }

    public function forwardDirection(): Vec3
    {
        $rotation = $this->worldRotationMatrix();
        $forward = $rotation * new Vec4(0, 0, -1, 0);
        return new Vec3($forward->x, $forward->y, $forward->z);
    }
}
