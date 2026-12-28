<?php

declare(strict_types=1);

namespace GameEngine\Physics;

use GL\Math\Vec3;

/** @internal Exact triangle tests for world-aligned boxes and line segments. */
final class TriangleCollision
{
    /** @param array{Vec3, Vec3, Vec3} $triangle */
    public static function sweepBox(Vec3 $center, Vec3 $extent, Vec3 $motion, array $triangle): ?SurfaceHit
    {
        [$a, $b, $c] = $triangle;
        $a = $a - $center;
        $b = $b - $center;
        $c = $c - $center;
        $ab = $b - $a;
        $bc = $c - $b;
        $ca = $a - $c;
        $surface = Vec3::cross($ab, $ca);
        $length = $surface->length();
        if ($length <= 0.0 || !is_finite($length)) {
            return null;
        }

        $entry = -INF;
        $exit = INF;
        $depth = INF;
        $entryNormal = $overlapNormal = null;
        foreach (self::axes($surface * (1.0 / $length), [$ab, $bc, $ca]) as $axis) {
            $radius = abs($axis->x) * $extent->x + abs($axis->y) * $extent->y + abs($axis->z) * $extent->z;
            $p = Vec3::dot($a, $axis);
            $q = Vec3::dot($b, $axis);
            $r = Vec3::dot($c, $axis);
            $left = $radius - min($p, $q, $r);
            $right = max($p, $q, $r) + $radius;
            $overlap = min($left, $right);
            if ($overlap < $depth) {
                $depth = $overlap;
                $overlapNormal = $left <= $right ? $axis * -1.0 : $axis;
            }

            $speed = Vec3::dot($motion, $axis);
            if ($speed === 0.0) {
                if ($overlap <= 0.0) {
                    return null;
                }
                continue;
            }
            $start = -$left / $speed;
            $end = $right / $speed;
            $near = min($start, $end);
            if ($near > $entry) {
                $entry = $near;
                $entryNormal = $speed > 0.0 ? $axis * -1.0 : $axis;
            }
            $exit = min($exit, max($start, $end));
            if ($entry > 1.0 || $exit <= $entry) {
                return null;
            }
        }
        if ($depth > 0.0 && $overlapNormal !== null) {
            return new SurfaceHit(0.0, $overlapNormal, $depth);
        }
        return $entry >= 0.0 && $entryNormal !== null ? new SurfaceHit($entry, $entryNormal) : null;
    }

    /** @param list<Vec3> $edges @return iterable<Vec3> */
    private static function axes(Vec3 $normal, array $edges): iterable
    {
        $box = [new Vec3(1, 0, 0), new Vec3(0, 1, 0), new Vec3(0, 0, 1)];
        yield $normal;
        yield from $box;
        foreach ($edges as $edge) {
            foreach ($box as $side) {
                $axis = Vec3::cross($edge, $side);
                $length = $axis->length();
                if ($length > 0.0 && is_finite($length)) {
                    yield $axis * (1.0 / $length);
                }
            }
        }
    }

    /** @param array{Vec3, Vec3, Vec3} $triangle */
    public static function ray(Vec3 $origin, Vec3 $motion, array $triangle): ?SurfaceHit
    {
        [$a, $b, $c] = $triangle;
        $ab = $b - $a;
        $ac = $c - $a;
        $cross = Vec3::cross($motion, $ac);
        $determinant = Vec3::dot($ab, $cross);
        $normal = Vec3::cross($ab, $ac);
        $norm = $normal->length();
        if ($norm <= 0.0 || !is_finite($norm) || abs($determinant) <= 1e-7 * $norm * $motion->length()) {
            return null;
        }
        $offset = $origin - $a;
        $u = Vec3::dot($offset, $cross) / $determinant;
        $edge = Vec3::cross($offset, $ab);
        $v = Vec3::dot($motion, $edge) / $determinant;
        $fraction = Vec3::dot($ac, $edge) / $determinant;
        if ($u < -1e-6 || $v < -1e-6 || $u + $v > 1.0 + 1e-6 || $fraction < 0.0 || $fraction > 1.0) {
            return null;
        }
        return new SurfaceHit($fraction, $normal * (($determinant > 0.0 ? 1.0 : -1.0) / $norm));
    }
}
