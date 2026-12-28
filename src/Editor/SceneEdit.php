<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;

/** @internal A reversible scene edit. */
final class SceneEdit
{
    /** @param Closure(): void $undo @param Closure(): void $redo */
    public function __construct(
        public readonly Closure $undo,
        public readonly Closure $redo,
    ) {
    }
}
