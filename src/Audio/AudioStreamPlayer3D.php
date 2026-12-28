<?php

declare(strict_types=1);

namespace GameEngine\Audio;

/** Emits positional audio in world units relative to the active camera. */
final class AudioStreamPlayer3D extends AudioStreamPlayer
{
    public float $unitSize = 1.0;
    public float $maxDistance = 30.0;

    public function __construct(string $name = 'AudioStreamPlayer3D')
    {
        parent::__construct($name);
    }
}
