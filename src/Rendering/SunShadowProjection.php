<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GL\Math\Mat4;
use GL\Math\Vec3;
use GL\Math\Vec4;

/** @internal Fits the shared sun shadow projection to the scene or the camera radius. */
final class SunShadowProjection
{
    /** @param array<array{Mat4, list<Vec4>, list<Mat4>}> $draws */
    public static function make(Vec3 $direction, array $draws, ?Vec3 $eye, float $distance, int $resolution): Mat4
    {
        $view = new Mat4();
        $up = abs($direction->y) > 0.98 ? new Vec3(0, 0, 1) : new Vec3(0, 1, 0);
        $view->lookAt($direction, new Vec3(), $up);
        $projection = new Mat4();

        if ($eye !== null && $distance > 0.0) {
            $center = $view * new Vec4($eye->x, $eye->y, $eye->z, 1.0);
            $extent = $distance + 1.0;
            $texel = 2.0 * $extent / $resolution;
            $x = round($center->x / $texel) * $texel;
            $y = round($center->y / $texel) * $texel;
            // Keep upstream casters that are outside the camera's field of view.
            $projection->ortho($x - $extent, $x + $extent, $y - $extent, $y + $extent,
                -$center->z - 2.0 * $extent, -$center->z + $extent);
            return $projection * $view;
        }

        $left = $bottom = $farZ = INF;
        $right = $top = $nearZ = -INF;
        $highest = 0.0;
        foreach ($draws as [$model, $corners, $joints]) {
            foreach ($joints === [] ? [$model] : array_map(static fn (Mat4 $joint): Mat4 => $model * $joint, $joints) as $transform) {
                foreach ($corners as $corner) {
                    $world = $transform * $corner;
                    $light = $view * $world;
                    $left = min($left, $light->x);
                    $right = max($right, $light->x);
                    $bottom = min($bottom, $light->y);
                    $top = max($top, $light->y);
                    $farZ = min($farZ, $light->z);
                    $nearZ = max($nearZ, $light->z);
                    $highest = max($highest, $world->y);
                }
            }
        }
        $projection->ortho($left - 1, $right + 1, $bottom - 1, $top + 1, -$nearZ - 1,
            -$farZ + 1 + $highest / max(0.08, $direction->y));
        return $projection * $view;
    }
}
