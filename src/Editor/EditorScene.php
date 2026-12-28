<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use GameEngine\Scene\Camera;
use GameEngine\Scene\Entity;
use GameEngine\Scene\Scene;
use GL\Math\Vec3;
use WeakMap;

/** @internal The scene and its editor state. */
final class EditorScene
{
    public int $nextSlot = 0;
    public ?Entity $selected = null;
    public ?Camera $previewCamera = null;
    /** @var array<string, Vec3> Orthographic view centers. */
    public array $viewCenters = [];
    /** @var array<string, float> Orthographic half sizes. */
    public array $viewHalfSizes = [];
    /** @var list<SceneEdit> */
    public array $undoHistory = [];
    /** @var list<SceneEdit> */
    public array $redoHistory = [];
    /** @var WeakMap<Entity, true> */
    public readonly WeakMap $collapsedBranches;
    /** @var array<string, int> */
    private array $nameCounts = [];

    public function __construct(
        public readonly string $name,
        public readonly Scene $scene,
    ) {
        $this->collapsedBranches = new WeakMap();
    }

    public function nextObjectName(string $base): string
    {
        $key = strtolower($base);
        $number = $this->nameCounts[$key] ?? 0;
        do {
            ++$number;
            $name = $number === 1 ? $base : "$base $number";
        } while ($this->scene->findEntity($name) !== null);
        $this->nameCounts[$key] = $number;

        return $name;
    }
}
