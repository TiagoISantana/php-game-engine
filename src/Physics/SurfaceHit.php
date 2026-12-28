<?php

declare(strict_types=1);

namespace GameEngine\Physics;

use GL\Math\Vec3;

/** @internal Time along a sweep, outward normal, and initial penetration. */
final class SurfaceHit
{
    public function __construct(
        public readonly float $fraction,
        public readonly Vec3 $normal,
        public readonly float $depth = 0.0,
    ) {
    }
}
