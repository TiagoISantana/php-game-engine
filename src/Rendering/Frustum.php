<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GL\Math\Mat4;
use GL\Math\Vec4;

/** @internal Conservative OpenGL clip-volume test for a mesh's local bounds. */
final class Frustum
{
    /** @param list<Vec4> $corners @param list<Mat4> $joints */
    public static function intersects(Mat4 $transform, array $corners, array $joints = []): bool
    {
        // Include unweighted vertices alongside the convex hull of the joint-transformed bounds.
        $outside = 0x3f;
        foreach ([null, ...$joints] as $joint) {
            $clipFromLocal = $joint === null ? $transform : $transform * $joint;
            foreach ($corners as $corner) {
                $point = $clipFromLocal * $corner;
                $w = $point->w;
                $planes = (int) ($point->x < -$w) | ((int) ($point->x > $w) << 1)
                    | ((int) ($point->y < -$w) << 2) | ((int) ($point->y > $w) << 3)
                    | ((int) ($point->z < -$w) << 4) | ((int) ($point->z > $w) << 5);
                $outside &= $planes;
                if ($outside === 0) {
                    return true;
                }
            }
        }
        return false;
    }
}
