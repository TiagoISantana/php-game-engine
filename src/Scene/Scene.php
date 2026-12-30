<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use GameEngine\Gameplay\FirstPersonSettings;
use GameEngine\Physics\PhysicsQueries;
use GameEngine\UI\Theme;
use GL\Math\Mat4;
use GL\Math\Vec3;
use InvalidArgumentException;

final class Scene
{
    /** @var array<int, Entity> */
    private array $entities = [];
    /** @var array<int, list<Entity>>|null */
    private ?array $children = null;
    /** @var array<int, CollisionObject3D>|null */
    private ?array $colliders = null;
    private ?Camera $activeCamera = null;

    public Vec3 $cameraPosition;
    public Vec3 $cameraTarget;
    public Vec3 $gravity;
    public bool $showGrid = false;
    public ?GlobalLighting $lighting = null;
    public ?FirstPersonSettings $firstPerson = null;
    public ?Theme $overlayTheme = null;
    public int $viewportLeftInset = 0;
    public int $viewportRightInset = 0;
    public string $status = '';
    /** @internal Game time for GPU animation. The editor uses window time. */
    public ?float $effectTime = null;
    /** Name of the project scene this scene extends. */
    public ?string $baseScene = null;

    public function __construct()
    {
        $this->cameraPosition = new Vec3(0, 0, 6);
        $this->cameraTarget = new Vec3(0, 0, 0);
        $this->gravity = new Vec3(0, -9.8, 0);
    }

    public function physicsQueries(): PhysicsQueries
    {
        return new PhysicsQueries($this);
    }

    public function add(Entity $entity, ?int $index = null): void
    {
        $id = spl_object_id($entity);
        if (!isset($this->entities[$id])) {
            $entity->attachTo($this);
            $this->children = null;
            if ($entity instanceof CollisionObject3D) {
                $this->colliders = null;
            }
        }
        if ($index === null || isset($this->entities[$id])) {
            $this->entities[$id] = $entity;
            return;
        }

        $this->entities = array_slice($this->entities, 0, $index, true)
            + [$id => $entity]
            + array_slice($this->entities, $index, null, true);
    }

    public function remove(Entity $entity): void
    {
        foreach ($this->subtree($entity) as $node) {
            unset($this->entities[spl_object_id($node)]);
            if ($node instanceof CollisionObject3D) {
                $this->colliders = null;
            }
            $node->attachTo(null);
            if ($node === $this->activeCamera) {
                $this->activeCamera = null;
            }
        }
        $this->children = null;
    }

    public function contains(Entity $entity): bool
    {
        return isset($this->entities[spl_object_id($entity)]);
    }

    /** Reparent a node while preserving its local transform. */
    public function reparent(Entity $entity, ?Entity $parent): void
    {
        $error = $this->reparentError($entity, $parent);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }
        $entity->attachTo($this, $parent);
        $this->children = null;
    }

    /** Checks whether a parent assignment is possible without changing the scene. */
    public function reparentError(Entity $entity, ?Entity $parent): ?string
    {
        if (!$this->contains($entity) || ($parent !== null && !$this->contains($parent))) {
            return 'Both nodes must belong to this scene.';
        }
        for ($ancestor = $parent; $ancestor !== null; $ancestor = $ancestor->parent()) {
            if ($ancestor === $entity) {
                return 'A node cannot be its own ancestor.';
            }
        }
        return null;
    }

    /** Moves a node before another node in scene order, or to the end when no anchor is given. */
    public function moveBefore(Entity $entity, ?Entity $parent, ?Entity $before): void
    {
        if ($before !== null && ($before === $entity || !$this->contains($before))) {
            throw new InvalidArgumentException('Choose another node in this scene to place the node before.');
        }
        $this->reparent($entity, $parent);
        $id = spl_object_id($entity);
        $ordered = [];
        foreach ($this->entities as $key => $node) {
            if ($node === $before) {
                $ordered[$id] = $entity;
            }
            if ($node !== $entity) {
                $ordered[$key] = $node;
            }
        }
        if ($before === null) {
            $ordered[$id] = $entity;
        }
        $this->entities = $ordered;
        if ($entity instanceof CollisionObject3D) {
            $this->colliders = null;
        }
    }

    /** @return iterable<array{Entity, int}> Nodes in tree order with their depth under the scene root. */
    public function tree(): iterable
    {
        $children = $this->childrenByParent();
        yield from self::walk($children[0] ?? [], $children);
    }

    /** @param list<Entity> $roots @param array<int, list<Entity>> $children */
    private static function walk(array $roots, array $children): iterable
    {
        $stack = [];
        foreach (array_reverse($roots) as $node) {
            $stack[] = [$node, 0];
        }
        while ($stack !== []) {
            [$node, $depth] = array_pop($stack);
            yield [$node, $depth];
            foreach (array_reverse($children[spl_object_id($node)] ?? []) as $child) {
                $stack[] = [$child, $depth + 1];
            }
        }
    }

    /** @return iterable<Entity> The root node followed by its descendants. */
    public function subtree(Entity $root): iterable
    {
        if ($this->contains($root)) {
            foreach (self::walk([$root], $this->childrenByParent()) as [$node]) {
                yield $node;
            }
        }
    }

    /** @return array<int, list<Entity>> */
    private function childrenByParent(): array
    {
        if ($this->children === null) {
            $children = [];
            foreach ($this->entities as $entity) {
                $parent = $entity->parent();
                $children[$parent === null ? 0 : spl_object_id($parent)][] = $entity;
            }
            $this->children = $children;
        }
        return $this->children;
    }

    public function setActiveCamera(?Camera $camera): void
    {
        if ($camera !== null && !isset($this->entities[spl_object_id($camera)])) {
            throw new InvalidArgumentException('Add the camera to the scene before activating it.');
        }
        $this->activeCamera = $camera;
    }

    public function activeCamera(): ?Camera
    {
        return $this->activeCamera;
    }

    public function findEntity(string $name): ?Entity
    {
        foreach ($this->entities as $entity) {
            if ($entity->name === $name) {
                return $entity;
            }
        }
        return null;
    }

    /** Looks up a slash-separated path from the scene root or a node. */
    public function findNode(string $path, ?Entity $from = null): ?Entity
    {
        $node = str_starts_with($path, '/') ? null : $from;
        $children = $this->childrenByParent();
        foreach (explode('/', trim($path, '/')) as $name) {
            if ($name === '.') {
                continue;
            }
            if ($name === '..') {
                $node = $node?->parent();
                continue;
            }
            $child = null;
            foreach ($children[$node === null ? 0 : spl_object_id($node)] ?? [] as $entity) {
                if ($entity->name === $name) {
                    $child = $entity;
                    break;
                }
            }
            if ($child === null) {
                return null;
            }
            $node = $child;
        }

        return $node;
    }

    public function pathTo(Entity $node, ?Entity $from = null): ?string
    {
        if (!$this->contains($node) || ($from !== null && !$this->contains($from))) {
            return null;
        }
        $target = $origin = [];
        for ($current = $node; $current !== null; $current = $current->parent()) {
            $target[] = $current;
        }
        for ($current = $from; $current !== null; $current = $current->parent()) {
            $origin[] = $current;
        }
        while ($target !== [] && $origin !== [] && end($target) === end($origin)) {
            array_pop($target);
            array_pop($origin);
        }
        $steps = array_fill(0, count($origin), '..');
        foreach (array_reverse($target) as $entry) {
            if ($entry->name === '' || $entry->name === '.' || $entry->name === '..' || str_contains($entry->name, '/')) {
                return null;
            }
            $steps[] = $entry->name;
        }
        $path = $steps === [] ? '.' : implode('/', $steps);
        return $this->findNode($path, $from) === $node ? $path : null;
    }

    /** @return list<Entity> */
    public function nodesInGroup(string $group): array
    {
        return array_values(array_filter($this->entities, static fn (Entity $node): bool => $node->isInGroup($group)));
    }

    public function emitToGroup(string $group, string $signal, mixed ...$arguments): void
    {
        foreach ($this->nodesInGroup($group) as $node) {
            if ($this->contains($node) && $node->isInGroup($group)) {
                $node->emitSignal($signal, ...$arguments);
            }
        }
    }

    /** @return iterable<Entity> */
    public function authoredEntities(): iterable
    {
        foreach ($this->entities as $node) {
            if ($node->originScene === null) {
                yield $node;
            }
        }
    }

    /** @return iterable<Entity> */
    public function entities(): iterable
    {
        yield from $this->entities;
    }

    /** @internal @return iterable<CollisionObject3D> Colliders in scene order. */
    public function collisionObjects(): iterable
    {
        yield from $this->colliders ??= array_filter($this->entities, static fn (Entity $node): bool => $node instanceof CollisionObject3D);
    }

    public function viewportWidth(int $windowWidth): int
    {
        return max(1, $windowWidth - $this->viewportLeftInset - $this->viewportRightInset);
    }

    public function framebufferViewportLeft(int $windowWidth, int $framebufferWidth): int
    {
        return (int) round($this->viewportLeftInset * $framebufferWidth / $windowWidth);
    }

    public function framebufferViewportWidth(int $windowWidth, int $framebufferWidth): int
    {
        $right = $this->viewportLeftInset + $this->viewportWidth($windowWidth);
        return max(1, (int) round($right * $framebufferWidth / $windowWidth)
            - $this->framebufferViewportLeft($windowWidth, $framebufferWidth));
    }

    public function viewProjection(float $aspect): Mat4
    {
        $view = new Mat4();
        $view->lookAt($this->cameraPosition, $this->cameraTarget, new Vec3(0, 1, 0));

        // Widen the vertical field of view in portrait windows to keep the horizontal view in frame.
        $fieldOfView = 2.0 * atan(tan(deg2rad(22.5)) / min(1.0, $aspect));
        $projection = new Mat4();
        $projection->perspective($fieldOfView, $aspect, 0.1, 100.0);

        return $projection * $view;
    }
}
