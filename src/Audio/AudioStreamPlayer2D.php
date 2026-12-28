<?php

declare(strict_types=1);

namespace GameEngine\Audio;

/** Pans audio from viewport pixel coordinates relative to the viewport center. */
final class AudioStreamPlayer2D extends AudioStreamPlayer
{
    public float $maxDistance = 1200.0;

    public function __construct(string $name = 'AudioStreamPlayer2D')
    {
        parent::__construct($name);
    }
}
