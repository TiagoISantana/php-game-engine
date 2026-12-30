<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\Mesh;
use Generator;
use GL\Buffer\FloatBuffer;
use GL\Math\Mat4;
use GL\Math\Vec3;
use GL\Math\Vec4;

/** @internal Builds a signed distance field from conservative triangle voxels. */
final class SignedDistanceField
{
    public const SIZE = 32;
    private const COUNT = self::SIZE ** 3;
    private const TRIANGLE_STRIDE = 3 * Mesh::COMPONENTS_PER_VERTEX;

    private function __construct(public readonly FloatBuffer $distanceAndAlbedo, public readonly FloatBuffer $normalAndEmission)
    {
    }

    /**
     * @param list<array{Mesh, Mat4, list<float>, float}> $solids Geometry and transforms captured for this build.
     * @return Generator<int, null, mixed, ?self>
     */
    public static function build(iterable $solids, Bounds3D $bounds, float $cellSize): Generator
    {
        $surfaces = [];
        $scale = 1.0 / $cellSize;
        $grid = new Mat4();
        $grid->scale(new Vec3($scale, $scale, $scale));
        $grid->translate(new Vec3(-$bounds->minimum->x, -$bounds->minimum->y, -$bounds->minimum->z));
        foreach ($solids as [$mesh, $model, $albedo, $emission]) {
            $albedo = array_map(static fn (float $value): float => max(0.0, min(1.0, $value)) ** 2.2, $albedo);
            $toGrid = $grid * $model;
            $vertices = $mesh->vertices;
            $count = count($vertices);
            for ($i = 0; $i < $count; $i += self::TRIANGLE_STRIDE) {
                $a = self::vertex($vertices, $i, $toGrid);
                $b = self::vertex($vertices, $i + Mesh::COMPONENTS_PER_VERTEX, $toGrid);
                $c = self::vertex($vertices, $i + 2 * Mesh::COMPONENTS_PER_VERTEX, $toGrid);
                yield from self::voxelize($a, $b, $c, $albedo, $emission, $surfaces);
                if ($i % (16 * self::TRIANGLE_STRIDE) === 0) {
                    yield;
                }
            }
            yield;
        }
        if ($surfaces === []) {
            return null;
        }

        [$outside, $closest] = yield from self::distanceTransform($surfaces, true);
        [$inside] = yield from self::distanceTransform($surfaces, false);
        $distanceAndAlbedo = new FloatBuffer();
        $normalAndEmission = new FloatBuffer();
        for ($i = 0; $i < self::COUNT; ++$i) {
            [$r, $g, $b, $nx, $ny, $nz, $emission] = $surfaces[$closest[$i]];
            // The zero crossing lies between the occupied and empty cell centers.
            $distance = isset($surfaces[$i]) ? 0.5 - sqrt(min($inside[$i], self::COUNT)) : sqrt($outside[$i]) - 0.5;
            $distanceAndAlbedo->pushArray([$r, $g, $b, $distance]);
            $normalAndEmission->pushArray([$nx, $ny, $nz, $emission]);
            if (($i & 255) === 255) {
                yield;
            }
        }
        return new self($distanceAndAlbedo, $normalAndEmission);
    }

    private static function vertex(array $vertices, int $offset, Mat4 $matrix): Vec3
    {
        $point = $matrix * new Vec4($vertices[$offset], $vertices[$offset + 1], $vertices[$offset + 2], 1.0);
        return new Vec3($point->x, $point->y, $point->z);
    }

    /** @param array<int, list<float>> $surfaces */
    private static function voxelize(Vec3 $a, Vec3 $b, Vec3 $c, array $albedo, float $emission, array &$surfaces): Generator
    {
        $first = $last = [];
        foreach (Bounds3D::AXES as $axis) {
            $first[] = (int) max(0, floor(min($a->{$axis}, $b->{$axis}, $c->{$axis}) - 1e-5));
            $last[] = (int) min(self::SIZE - 1, floor(max($a->{$axis}, $b->{$axis}, $c->{$axis}) + 1e-5));
        }
        if ($first[0] > $last[0] || $first[1] > $last[1] || $first[2] > $last[2]) {
            return;
        }
        $ab = $b - $a;
        $ac = $c - $a;
        $normal = Vec3::cross($ab, $ac);
        $length = $normal->length();
        if ($length < 1e-7 || !is_finite($length)) {
            return;
        }
        $normal = $normal / $length;
        $surface = [...$albedo, $normal->x, $normal->y, $normal->z, $emission];
        if ($first === $last) {
            $surfaces[($first[2] * self::SIZE + $first[1]) * self::SIZE + $first[0]] = $surface;
            return;
        }

        $axes = [$normal];
        foreach ([$ab, $ac, $c - $b] as $edge) {
            $axes[] = new Vec3(0, $edge->z, -$edge->y);
            $axes[] = new Vec3(-$edge->z, 0, $edge->x);
            $axes[] = new Vec3($edge->y, -$edge->x, 0);
        }
        $limits = [];
        foreach ($axes as $axis) {
            $padding = (abs($axis->x) + abs($axis->y) + abs($axis->z)) * 0.50001;
            $p = Vec3::dot($a, $axis);
            $q = Vec3::dot($b, $axis);
            $r = Vec3::dot($c, $axis);
            $limits[] = [$axis->x, $axis->y, $axis->z, min($p, $q, $r) - $padding, max($p, $q, $r) + $padding];
        }
        for ($z = $first[2]; $z <= $last[2]; ++$z) {
            for ($y = $first[1]; $y <= $last[1]; ++$y) {
                if (($y - $first[1]) % 4 === 0 && ($y !== $first[1] || $z !== $first[2])) {
                    yield;
                }
                $row = ($z * self::SIZE + $y) * self::SIZE;
                for ($x = $first[0]; $x <= $last[0]; ++$x) {
                    foreach ($limits as [$u, $v, $w, $min, $max]) {
                        $projection = $u * ($x + 0.5) + $v * ($y + 0.5) + $w * ($z + 0.5);
                        if ($projection < $min || $projection > $max) {
                            continue 2;
                        }
                    }
                    $surfaces[$row + $x] = $surface;
                }
            }
        }
    }

    /** @return Generator<int, null, mixed, array{list<float>, list<int>}> Squared distances and closest seed indices. */
    private static function distanceTransform(array $surfaces, bool $occupied): Generator
    {
        $distances = $sources = [];
        for ($i = 0; $i < self::COUNT; ++$i) {
            $seed = isset($surfaces[$i]) === $occupied;
            $distances[] = $seed ? 0.0 : INF;
            $sources[] = $seed ? $i : -1;
            if (($i & 511) === 511) {
                yield;
            }
        }
        // Each axis transforms a line using the lower envelope of squared-distance parabolas.
        foreach ([1, self::SIZE, self::SIZE ** 2] as $stride) {
            $nextDistances = array_fill(0, self::COUNT, INF);
            $nextSources = array_fill(0, self::COUNT, -1);
            $lines = 0;
            for ($block = 0; $block < self::COUNT; $block += self::SIZE * $stride) {
                for ($offset = 0; $offset < $stride; ++$offset) {
                    if (++$lines % 16 === 0) {
                        yield;
                    }
                    $base = $block + $offset;
                    $sites = $starts = [];
                    $last = -1;
                    for ($q = 0; $q < self::SIZE; ++$q) {
                        $distance = $distances[$base + $q * $stride];
                        if ($distance === INF) {
                            continue;
                        }
                        while ($last >= 0) {
                            $p = $sites[$last];
                            $crossing = ($distance + $q * $q - $distances[$base + $p * $stride] - $p * $p) / (2 * ($q - $p));
                            if ($crossing > $starts[$last]) {
                                break;
                            }
                            --$last;
                        }
                        $sites[++$last] = $q;
                        $starts[$last] = $last === 0 ? -INF : $crossing;
                    }
                    if ($last < 0) {
                        continue;
                    }
                    $site = 0;
                    for ($q = 0; $q < self::SIZE; ++$q) {
                        while ($site < $last && $starts[$site + 1] < $q) {
                            ++$site;
                        }
                        $p = $sites[$site];
                        $source = $base + $p * $stride;
                        $index = $base + $q * $stride;
                        $nextDistances[$index] = $distances[$source] + ($p - $q) ** 2;
                        $nextSources[$index] = $sources[$source];
                    }
                }
            }
            [$distances, $sources] = [$nextDistances, $nextSources];
        }
        return [$distances, $sources];
    }
}
