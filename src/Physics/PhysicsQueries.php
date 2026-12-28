<?php

declare(strict_types=1);

namespace GameEngine\Physics;

use GameEngine\Scene\Area3D;
use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\CollisionObject3D;
use GameEngine\Scene\CollisionShape;
use GameEngine\Scene\PhysicsBody3D;
use GameEngine\Scene\Scene;
use GameEngine\Scene\StaticBody3D;
use GL\Math\Vec3;
use InvalidArgumentException;

/** Queries box and static triangle colliders in world coordinates. */
final class PhysicsQueries
{
    public function __construct(private readonly Scene $scene)
    {
    }

    /** @param list<CollisionObject3D> $exclude */
    public function raycast(Vec3 $from, Vec3 $to, int $mask = CollisionObject3D::ALL_LAYERS, array $exclude = [], bool $includeAreas = false): ?PhysicsHit
    {
        return $this->sweep($from, $to - $from, new Vec3(0, 0, 0), $mask, $exclude, $includeAreas);
    }

    /** @param list<CollisionObject3D> $exclude */
    public function castBox(
        Bounds3D $box,
        Vec3 $motion,
        int $mask = CollisionObject3D::ALL_LAYERS,
        array $exclude = [],
        bool $includeAreas = false,
        bool $blockingOnly = false,
    ): ?PhysicsHit {
        self::validateBox($box);
        $extent = ($box->maximum - $box->minimum) * 0.5;
        return $this->sweep($box->minimum + $extent, $motion, $extent, $mask, $exclude, $includeAreas, $box, $blockingOnly);
    }

    /** @param list<CollisionObject3D> $exclude @return list<CollisionObject3D> */
    public function overlapBox(Bounds3D $box, int $mask = CollisionObject3D::ALL_LAYERS, array $exclude = [], bool $includeAreas = false): array
    {
        self::validateBox($box);
        $hits = [];
        foreach ($this->colliders($mask, $exclude, $includeAreas) as [$node, $bounds, $triangles]) {
            if ($triangles?->overlapsBox($box) ?? $box->overlaps($bounds)) {
                $hits[] = $node;
            }
        }
        return $hits;
    }

    private function sweep(
        Vec3 $origin,
        Vec3 $motion,
        Vec3 $extent,
        int $mask,
        array $exclude,
        bool $includeAreas,
        ?Bounds3D $box = null,
        bool $blockingOnly = false,
    ): ?PhysicsHit {
        foreach (Bounds3D::AXES as $axis) {
            if (!is_finite($origin->{$axis}) || !is_finite($motion->{$axis})) {
                throw new InvalidArgumentException('Physics queries need finite coordinates.');
            }
        }
        $hit = null;
        $region = ($box ?? new Bounds3D($origin, $origin))->swept($motion);
        foreach ($this->colliders($mask, $exclude, $includeAreas) as [$node, $bounds, $triangles]) {
            if (!$region->intersects($bounds)) {
                continue;
            }
            if ($triangles !== null) {
                $entry = $box === null ? $triangles->raycast($origin, $motion) : $triangles->sweepBox($box, $motion, $blockingOnly);
            } else {
                // Sweeping a box against a box is a ray test with expanded bounds.
                $expanded = new Bounds3D($bounds->minimum - $extent, $bounds->maximum + $extent);
                $entry = self::boxEntry($expanded, $origin, $motion, $blockingOnly);
            }
            if ($entry === null || ($hit !== null && $entry->fraction >= $hit->fraction)) {
                continue;
            }
            $hit = new PhysicsHit($node, $entry->fraction, $origin + $motion * $entry->fraction, $entry->normal);
            if ($entry->fraction === 0.0) {
                break;
            }
        }
        return $hit;
    }

    private static function boxEntry(Bounds3D $bounds, Vec3 $origin, Vec3 $motion, bool $blockingOnly): ?SurfaceHit
    {
        if ($blockingOnly) {
            foreach (Bounds3D::AXES as $axis) {
                if ($motion->{$axis} === 0.0 && ($origin->{$axis} <= $bounds->minimum->{$axis} || $origin->{$axis} >= $bounds->maximum->{$axis})) {
                    return null;
                }
            }
        }
        $entry = $bounds->intersectSegment($origin, $motion);
        if ($entry === null || ($blockingOnly && $entry[1] === null)) {
            return null;
        }
        [$fraction, $axis, $sign] = $entry;
        $normal = new Vec3(0, 0, 0);
        if ($axis !== null) {
            $normal->{$axis} = $sign;
        }
        return new SurfaceHit($fraction, $normal);
    }

    /** @return iterable<array{CollisionObject3D, Bounds3D, ?TriangleCollider}> */
    private function colliders(int $mask, array $exclude, bool $includeAreas): iterable
    {
        foreach ($this->scene->collisionObjects() as $node) {
            if ((!$includeAreas && $node instanceof Area3D)
                || ($node->collisionLayer & $mask) === 0 || in_array($node, $exclude, true)) {
                continue;
            }
            if ($node instanceof StaticBody3D && $node->collisionShape === CollisionShape::Mesh) {
                $triangles = TriangleCollider::forBody($node);
                if ($triangles !== null) {
                    yield [$node, $triangles->bounds, $triangles];
                }
                continue;
            }
            $bounds = $node instanceof PhysicsBody3D ? $node->collisionBounds() : Bounds3D::forNode($node);
            if ($bounds->hasVolume()) {
                yield [$node, $bounds, null];
            }
        }
    }

    private static function validateBox(Bounds3D $box): void
    {
        if (!$box->hasVolume()) {
            throw new InvalidArgumentException('A physics query box needs finite bounds and positive size.');
        }
    }
}
