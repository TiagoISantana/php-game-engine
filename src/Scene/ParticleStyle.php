<?php

declare(strict_types=1);

namespace GameEngine\Scene;

enum ParticleStyle: string
{
    case Point = 'point';
    case Flame = 'flame';
    case Ember = 'ember';
}
