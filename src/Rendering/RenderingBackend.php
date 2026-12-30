<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

enum RenderingBackend: string
{
    case OpenGL = 'opengl';
    case Metal = 'metal';

    public function label(): string
    {
        return $this === self::Metal ? 'Metal' : 'OpenGL';
    }
}
