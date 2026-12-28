<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GameEngine\Physics\TriangleMesh;
use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\Entity;
use GL\Buffer\FloatBuffer;
use GL\Math\Vec3;

/** @internal Builds a signed distance field from conservative triangle voxels. */
final class SignedDistanceField
{
    public const SIZE = 32;
    private const COUNT = self::SIZE ** 3;

    private function __construct(public readonly FloatBuffer $distanceAndAlbedo, public readonly FloatBuffer $normalAndEmission)
    {
    }

    /** @param iterable<Entity> $solids */
    public static function build(iterable $solids, Bounds3D $bounds, float $cellSize): ?self
    {
        $surfaces = [];
        foreach ($solids as $node) {
            $inverse = $node->inverseModelMatrix();
            if ($inverse === null) {
                continue;
            }
            $mesh = $node->mesh;
            $material = $node->material;
            $albedo = $material?->albedo ?? array_slice($mesh->vertices, 3, 3);
            $albedo = array_map(static fn (float $value): float => max(0.0, min(1.0, $value)) ** 2.2, $albedo);
            $emission = $material?->emission ?? 0.0;
            foreach (TriangleMesh::forMesh($mesh)->triangles($bounds->transformed($inverse), $node->modelMatrix()) as [$a, $b, $c]) {
                self::voxelize(
                    ($a - $bounds->minimum) / $cellSize,
                    ($b - $bounds->minimum) / $cellSize,
                    ($c - $bounds->minimum) / $cellSize,
                    $albedo, $emission, $surfaces,
                );
            }
        }
        if ($surfaces === []) {
            return null;
        }

        [$outside, $closest] = self::distanceTransform($surfaces, true);
        [$inside] = self::distanceTransform($surfaces, false);
        $distanceAndAlbedo = new FloatBuffer();
        $normalAndEmission = new FloatBuffer();
        for ($i = 0; $i < self::COUNT; ++$i) {
            [$r, $g, $b, $nx, $ny, $nz, $emission] = $surfaces[$closest[$i]];
            // The zero crossing lies between the occupied and empty cell centers.
            $distance = isset($surfaces[$i]) ? 0.5 - sqrt(min($inside[$i], self::COUNT)) : sqrt($outside[$i]) - 0.5;
            foreach ([$r, $g, $b, $distance] as $value) {
                $distanceAndAlbedo->push($value);
            }
            foreach ([$nx, $ny, $nz, $emission] as $value) {
                $normalAndEmission->push($value);
            }
        }
        return new self($distanceAndAlbedo, $normalAndEmission);
    }

    /** @param array<int, list<float>> $surfaces */
    private static function voxelize(Vec3 $a, Vec3 $b, Vec3 $c, array $albedo, float $emission, array &$surfaces): void
    {
        $ab = $b - $a;
        $ac = $c - $a;
        $normal = Vec3::cross($ab, $ac);
        $length = $normal->length();
        if ($length < 1e-7 || !is_finite($length)) {
            return;
        }
        $normal = $normal / $length;
        $first = $last = [];
        foreach (Bounds3D::AXES as $axis) {
            $first[] = (int) max(0, floor(min($a->{$axis}, $b->{$axis}, $c->{$axis}) - 1e-5));
            $last[] = (int) min(self::SIZE - 1, floor(max($a->{$axis}, $b->{$axis}, $c->{$axis}) + 1e-5));
        }
        if ($first[0] > $last[0] || $first[1] > $last[1] || $first[2] > $last[2]) {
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
        $surface = [...$albedo, $normal->x, $normal->y, $normal->z, $emission];
        for ($z = $first[2]; $z <= $last[2]; ++$z) {
            for ($y = $first[1]; $y <= $last[1]; ++$y) {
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

    /** @return array{list<float>, list<int>} Squared distances to the closest seed and its cell index. */
    private static function distanceTransform(array $surfaces, bool $occupied): array
    {
        $distances = $sources = [];
        for ($i = 0; $i < self::COUNT; ++$i) {
            $seed = isset($surfaces[$i]) === $occupied;
            $distances[] = $seed ? 0.0 : INF;
            $sources[] = $seed ? $i : -1;
        }
        // Each axis transforms a line using the lower envelope of squared-distance parabolas.
        foreach ([1, self::SIZE, self::SIZE ** 2] as $stride) {
            $nextDistances = array_fill(0, self::COUNT, INF);
            $nextSources = array_fill(0, self::COUNT, -1);
            for ($block = 0; $block < self::COUNT; $block += self::SIZE * $stride) {
                for ($offset = 0; $offset < $stride; ++$offset) {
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
