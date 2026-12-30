<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\Entity;
use GameEngine\Scene\GlobalLighting;
use GameEngine\Scene\Mesh;
use GameEngine\Scene\MeshInstance3D;
use GameEngine\Scene\Scene;
use GameEngine\Scene\SkinnedMesh3D;
use Generator;
use GL\Buffer\FloatBuffer;
use GL\Math\Mat4;
use GL\Math\Vec3;
use WeakMap;

/** @internal Reuses local triangle trees and updates world-space instances as they move. */
final class RayShadowScene
{
    public const MAX_TEXELS = 2_000_000;
    public const OFF = [0.0, 0.0, 0.0, 0.0];
    private const MESH_BUDGET_NS = 1_500_000;
    private const TRIANGLE_STRIDE = 3 * Mesh::COMPONENTS_PER_VERTEX;

    private ?Scene $scene = null;
    private FloatBuffer $meshes;
    private ?FloatBuffer $instances = null;
    private ?Generator $build = null;
    private array $instanceStamp = [];
    private int $meshVersion = 0;
    /** @var WeakMap<Mesh, array{int, int}|false> */
    private WeakMap $roots;
    /** @var WeakMap<Entity, array{int, Bounds3D, ?Mat4}> */
    private WeakMap $transforms;

    public function __construct(private readonly int $maxTexels = self::MAX_TEXELS)
    {
    }

    public static function enabled(?GlobalLighting $lighting): bool
    {
        return $lighting?->enabled && $lighting->rayTracedShadows && $lighting->rayShadowStrength > 0.0;
    }

    /** @param list<ViewportProjection> $views */
    public static function view(array $views): ?ViewportProjection
    {
        foreach ($views as $view) {
            if ($view->kind === ViewportKind::Perspective) {
                return $view;
            }
        }
        return null;
    }

    /** @return array{array{float, float, float, float}, ?FloatBuffer, ?FloatBuffer, int} */
    public function update(Scene $scene, Vec3 $eye, array $positions, array $colors): array
    {
        if ($this->scene !== $scene) {
            $this->scene = $scene;
            $this->meshes = new FloatBuffer();
            $this->roots = new WeakMap();
            $this->transforms = new WeakMap();
            $this->instances = $this->build = null;
            $this->instanceStamp = [];
            ++$this->meshVersion;
        }
        $lighting = $scene->lighting;
        $radius = max(4.0, min(80.0, $lighting->rayShadowDistance));
        $nearLights = [];
        for ($i = 0, $count = count($positions); $i < $count; $i += 4) {
            if ((int) $colors[$i + 3] % 4 === 0) {
                continue;
            }
            [$x, $y, $z, $range] = array_slice($positions, $i, 4);
            $distance = ($x - $eye->x) ** 2 + ($y - $eye->y) ** 2 + ($z - $eye->z) ** 2;
            if ($distance < ($range + $radius) ** 2) {
                $nearLights[] = [$distance, intdiv($i, 4), $x, $y, $z, $range ** 2];
            }
        }
        if ($nearLights === []) {
            return [self::OFF, null, null, $this->meshVersion];
        }
        usort($nearLights, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $nearLights = array_slice($nearLights, 0, (int) max(1, min(4, round($lighting->rayShadowLightLimit))));

        $mask = 0;
        foreach ($nearLights as [, $index]) {
            $mask |= 1 << $index;
        }
        $casters = $missing = [];
        foreach ($scene->entities() as $node) {
            if ($node->mesh === null || $node instanceof SkinnedMesh3D || $node->isInGroup('no_ray_shadow')
                || ($node instanceof MeshInstance3D && !$node->visibleAtDistance(Vec3::distance($node->worldPosition(), $eye)))) {
                continue;
            }
            $revision = $node->transformRevision();
            $transform = $this->transforms[$node] ?? null;
            if ($transform === null || $transform[0] !== $revision) {
                $transform = $this->transforms[$node] = [$revision, Bounds3D::forNode($node), $node->inverseModelMatrix()];
            }
            [, $bounds, $inverse] = $transform;
            if ($inverse === null || !self::withinLights($bounds, $nearLights)) {
                continue;
            }
            $casters[] = [$node, $revision, $bounds, $inverse];
            if (!isset($this->roots[$node->mesh])) {
                $missing[spl_object_id($node->mesh)] = $node->mesh;
            }
        }
        if ($this->build === null && $missing !== []) {
            $this->build = $this->buildMeshes($missing);
        }
        if ($this->build !== null) {
            $deadline = hrtime(true) + self::MESH_BUDGET_NS;
            while (hrtime(true) < $deadline && $this->build->valid()) {
                $this->build->next();
            }
            if (!$this->build->valid()) {
                $this->build = null;
            }
        }

        $items = $stamp = [];
        foreach ($casters as [$node, $revision, $bounds, $inverse]) {
            $root = $this->roots[$node->mesh] ?? false;
            if ($root !== false) {
                $items[] = [[$bounds->minimum->x, $bounds->minimum->y, $bounds->minimum->z],
                    [$bounds->maximum->x, $bounds->maximum->y, $bounds->maximum->z], [$inverse, $root]];
                $stamp[] = [$node, $revision];
            }
        }
        if ($stamp !== $this->instanceStamp) {
            $this->instanceStamp = $stamp;
            $this->instances = $items === [] ? null : self::buildInstances($items);
        }
        $end = $this->instances === null ? 0 : intdiv($this->instances->size(), 4);
        if ($end === 0 || $end > $this->maxTexels) {
            return [self::OFF, null, null, $this->meshVersion];
        }
        return [[min(1.0, $lighting->rayShadowStrength), $radius, (float) $mask, (float) $end],
            $this->meshes, $this->instances, $this->meshVersion];
    }

    private static function withinLights(Bounds3D $bounds, array $lights): bool
    {
        $min = $bounds->minimum;
        $max = $bounds->maximum;
        foreach ($lights as [, , $x, $y, $z, $rangeSquared]) {
            $dx = max(0.0, $min->x - $x, $x - $max->x);
            $dy = max(0.0, $min->y - $y, $y - $max->y);
            $dz = max(0.0, $min->z - $z, $z - $max->z);
            if ($dx * $dx + $dy * $dy + $dz * $dz < $rangeSquared) {
                return true;
            }
        }
        return false;
    }

    /** @param array<int, Mesh> $meshes */
    private function buildMeshes(array $meshes): Generator
    {
        $new = [];
        foreach ($meshes as $mesh) {
            $start = intdiv($this->meshes->size(), 4);
            $triangles = intdiv(count($mesh->vertices), self::TRIANGLE_STRIDE);
            if ($start + 7 * $triangles > $this->maxTexels) {
                $this->roots[$mesh] = false;
                continue;
            }
            $vertices = $mesh->vertices;
            $items = [];
            $stride = Mesh::COMPONENTS_PER_VERTEX;
            for ($i = 0; $i < count($vertices); $i += self::TRIANGLE_STRIDE) {
                $low = $high = [];
                for ($axis = 0; $axis < 3; ++$axis) {
                    $a = $vertices[$i + $axis];
                    $b = $vertices[$i + $stride + $axis];
                    $c = $vertices[$i + 2 * $stride + $axis];
                    $low[] = min($a, $b, $c);
                    $high[] = max($a, $b, $c);
                }
                $items[] = [$low, $high, $i];
                if (count($items) % 128 === 0) {
                    yield;
                }
            }
            yield from RayShadowBvh::write($items, $this->meshes, 4, static function (FloatBuffer $buffer, int $offset) use ($vertices, $stride): void {
                [$x, $y, $z] = [$vertices[$offset], $vertices[$offset + 1], $vertices[$offset + 2]];
                $b = $offset + $stride;
                $c = $b + $stride;
                $buffer->pushArray([$x, $y, $z, 0.0, $vertices[$b] - $x, $vertices[$b + 1] - $y, $vertices[$b + 2] - $z, 0.0,
                    $vertices[$c] - $x, $vertices[$c + 1] - $y, $vertices[$c + 2] - $z, 0.0]);
            });
            $new[] = [$mesh, [$start, intdiv($this->meshes->size(), 4)]];
            yield;
        }
        foreach ($new as [$mesh, $root]) {
            $this->roots[$mesh] = $root;
        }
        if ($new !== []) {
            ++$this->meshVersion;
        }
    }

    private static function buildInstances(array $items): FloatBuffer
    {
        $data = new FloatBuffer();
        $tree = RayShadowBvh::write($items, $data, 1, static function (FloatBuffer $buffer, array $entry): void {
            [$inverse, [$start, $end]] = $entry;
            for ($i = 0; $i < 3; ++$i) {
                $buffer->pushArray([$inverse[$i], $inverse[$i + 4], $inverse[$i + 8], $inverse[$i + 12]]);
            }
            $buffer->pushArray([(float) $start, (float) $end, 0.0, 0.0]);
        });
        foreach ($tree as $_) {
            // The instance tree has one entry per node and can publish in the same frame.
        }
        return $data;
    }
}
