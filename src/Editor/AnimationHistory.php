<?php

declare(strict_types=1);

namespace GameEngine\Editor;

/** @internal Undo and redo for a staged editor document. */
final class AnimationHistory
{
    private array $undo = [];
    private array $redo = [];

    public function record(array $before, array $after): void
    {
        if ($before !== $after) {
            $this->undo[] = $before;
            $this->redo = [];
        }
    }

    public function step(array $current, bool $redo): ?array
    {
        if ($redo) {
            $next = array_pop($this->redo);
            if ($next !== null) {
                $this->undo[] = $current;
            }
            return $next;
        }
        $previous = array_pop($this->undo);
        if ($previous !== null) {
            $this->redo[] = $current;
        }
        return $previous;
    }
}
