<?php

declare(strict_types=1);

namespace GameEngine\Scene;

/** A transformable reference to another scene in the project. */
final class SceneInstance3D extends Entity
{
    public function __construct(public readonly string $sourceScene, string $name)
    {
        parent::__construct(null, $name);
    }
}
