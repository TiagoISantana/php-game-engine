<?php

declare(strict_types=1);

namespace GameEngine\Scene;

/** A looping emitter whose particle motion is evaluated in the vertex shader. */
final class GPUParticles3D extends Entity
{
    public int $amount = 384;
    public float $lifetime = 2.5;
    public float $speed = 2.8;
    public float $pointSize = 12.0;
    public ParticleStyle $style = ParticleStyle::Point;
    /** @var array{float, float, float} */
    public array $color = [0.42, 0.73, 1.0];

    public function __construct(string $name = 'GPUParticles3D')
    {
        parent::__construct(null, $name);
    }
}
