<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use GL\Math\Vec3;

/** @internal An independent copy of an entity's transform. */
final class TransformSnapshot
{
    private const EPSILON_SQUARED = 1.0e-12;

    private function __construct(
        private readonly Vec3 $position,
        private readonly Vec3 $rotation,
        private readonly Vec3 $scale,
    ) {
    }

    public static function capture(Entity $entity): self
    {
        return new self($entity->position->copy(), $entity->rotation->copy(), $entity->scale->copy());
    }

    public function applyTo(Entity $entity): void
    {
        $entity->position = $this->position->copy();
        $entity->rotation = $this->rotation->copy();
        $entity->scale = $this->scale->copy();
    }

    public function matches(Entity $entity): bool
    {
        return Vec3::distance2($this->position, $entity->position) <= self::EPSILON_SQUARED
            && Vec3::distance2($this->rotation, $entity->rotation) <= self::EPSILON_SQUARED
            && Vec3::distance2($this->scale, $entity->scale) <= self::EPSILON_SQUARED;
    }
}
