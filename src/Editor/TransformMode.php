<?php

declare(strict_types=1);

namespace GameEngine\Editor;

/** @internal Tools available in the editor viewport. */
enum TransformMode: string
{
    case Move = 'Move';
    case Rotate = 'Rotate';
    case Scale = 'Scale';
}
