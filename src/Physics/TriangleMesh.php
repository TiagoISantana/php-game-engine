<?php

declare(strict_types=1);

namespace GameEngine\Physics;

use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\Mesh;
use GL\Math\Mat4;
use GL\Math\Vec3;
use GL\Math\Vec4;
use WeakMap;

/** @internal A bounds hierarchy shared by all colliders using a mesh. */
final class TriangleMesh
{
    private const STRIDE = 3 * Mesh::COMPONENTS_PER_VERTEX;
    /** @var WeakMap<Mesh, self>|null */
    private static ?WeakMap $meshes = null;
    private readonly array $tree;

    /** @param list<float> $vertices */
    private function __construct(private readonly array $vertices)
    {
        $triangles = [];
        $count = count($vertices);
        for ($offset = 0; $offset < $count; $offset += self::STRIDE) {
            $low = $high = [];
            for ($axis = 0; $axis < 3; ++$axis) {
                $a = $vertices[$offset + $axis];
                $b = $vertices[$offset + Mesh::COMPONENTS_PER_VERTEX + $axis];
                $c = $vertices[$offset + 2 * Mesh::COMPONENTS_PER_VERTEX + $axis];
                $low[] = min($a, $b, $c);
                $high[] = max($a, $b, $c);
            }
            $triangles[] = [$offset, $low, $high];
        }
        $this->tree = self::build($triangles);
    }

    public static function forMesh(Mesh $mesh): self
    {
        $cache = self::$meshes ??= new WeakMap();
        return $cache[$mesh] ??= new self($mesh->vertices);
    }

    /** @return iterable<array{Vec3, Vec3, Vec3}> */
    public function triangles(Bounds3D $localRegion, Mat4 $model): iterable
    {
        foreach (self::offsets($this->tree, $localRegion) as $offset) {
            $triangle = [];
            for ($corner = 0; $corner < 3; ++$corner) {
                $i = $offset + $corner * Mesh::COMPONENTS_PER_VERTEX;
                $point = $model * new Vec4($this->vertices[$i], $this->vertices[$i + 1], $this->vertices[$i + 2], 1.0);
                $triangle[] = new Vec3($point->x, $point->y, $point->z);
            }
            yield $triangle;
        }
    }

    private static function build(array $triangles): array
    {
        $low = [INF, INF, INF];
        $high = [-INF, -INF, -INF];
        foreach ($triangles as [, $minimum, $maximum]) {
            for ($axis = 0; $axis < 3; ++$axis) {
                $low[$axis] = min($low[$axis], $minimum[$axis]);
                $high[$axis] = max($high[$axis], $maximum[$axis]);
            }
        }
        $bounds = new Bounds3D(new Vec3(...$low), new Vec3(...$high));
        $count = count($triangles);
        if ($count <= 8) {
            return [$bounds, array_column($triangles, 0), null];
        }
        $lengths = [$high[0] - $low[0], $high[1] - $low[1], $high[2] - $low[2]];
        $axis = array_search(max($lengths), $lengths, true);
        usort($triangles, static fn (array $a, array $b): int => ($a[1][$axis] + $a[2][$axis]) <=> ($b[1][$axis] + $b[2][$axis]));
        $half = intdiv($count, 2);
        return [$bounds, self::build(array_slice($triangles, 0, $half)), self::build(array_slice($triangles, $half))];
    }

    /** @return iterable<int> */
    private static function offsets(array $tree, Bounds3D $region): iterable
    {
        [$bounds, $left, $right] = $tree;
        if (!$bounds->intersects($region)) {
            return;
        }
        if ($right === null) {
            yield from $left;
            return;
        }
        yield from self::offsets($left, $region);
        yield from self::offsets($right, $region);
    }
}
