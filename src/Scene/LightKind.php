<?php

declare(strict_types=1);

namespace GameEngine\Scene;

enum LightKind: string
{
    case Directional = 'DirectionalLight3D';
    case Omni = 'OmniLight3D';
    case Spot = 'SpotLight3D';
}
