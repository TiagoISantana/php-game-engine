<?php

declare(strict_types=1);

namespace GameEngine\Physics;

use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\Mesh;
use GameEngine\Scene\StaticBody3D;
use GL\Math\Mat4;
use GL\Math\Vec3;
use WeakMap;

/** @internal A transformed triangle surface for static collision and queries. */
final class TriangleCollider
{
    /** @var WeakMap<StaticBody3D, array{int, ?self}>|null */
    private static ?WeakMap $colliders = null;

    private function __construct(
        private readonly Mesh $mesh,
        private readonly Mat4 $model,
        private readonly Mat4 $inverse,
        public readonly Bounds3D $bounds,
    ) {
    }

    public static function forBody(StaticBody3D $body): ?self
    {
        $cache = self::$colliders ??= new WeakMap();
        $revision = $body->transformRevision();
        $entry = $cache[$body] ?? null;
        if ($entry !== null && $entry[0] === $revision) {
            return $entry[1];
        }
        $mesh = $body->collisionSource();
        $inverse = $body->inverseModelMatrix();
        $collider = null;
        if ($mesh !== null && $inverse !== null) {
            $model = $body->modelMatrix();
            $collider = new self($mesh, $model, $inverse, Bounds3D::forMesh($mesh, $model));
        }
        $cache[$body] = [$revision, $collider];
        return $collider;
    }

    public function sweepBox(Bounds3D $box, Vec3 $motion, bool $blockingOnly = false): ?SurfaceHit
    {
        $region = $box->swept($motion);
        if (!$this->bounds->intersects($region)) {
            return null;
        }
        $extent = ($box->maximum - $box->minimum) * 0.5;
        $center = $box->minimum + $extent;
        $closest = null;
        foreach (TriangleMesh::forMesh($this->mesh)->triangles($region->transformed($this->inverse), $this->model) as $triangle) {
            $hit = TriangleCollision::sweepBox($center, $extent, $motion, $triangle);
            if ($hit !== null && (!$blockingOnly || Vec3::dot($motion, $hit->normal) < 0.0)
                && ($closest === null || $hit->fraction < $closest->fraction
                    || ($hit->fraction === $closest->fraction && $hit->depth < $closest->depth))) {
                $closest = $hit;
            }
        }
        return $closest;
    }

    public function overlapsBox(Bounds3D $box): bool
    {
        return $this->sweepBox($box, new Vec3(0, 0, 0)) !== null;
    }

    public function raycast(Vec3 $origin, Vec3 $motion): ?SurfaceHit
    {
        $region = (new Bounds3D($origin, $origin))->swept($motion);
        if (!$this->bounds->intersects($region)) {
            return null;
        }
        $closest = null;
        foreach (TriangleMesh::forMesh($this->mesh)->triangles($region->transformed($this->inverse), $this->model) as $triangle) {
            $hit = TriangleCollision::ray($origin, $motion, $triangle);
            if ($hit !== null && ($closest === null || $hit->fraction < $closest->fraction)) {
                $closest = $hit;
            }
        }
        return $closest;
    }
}
