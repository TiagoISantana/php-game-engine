<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use InvalidArgumentException;
use RuntimeException;
use SplObjectStorage;
use Throwable;

/** Resolves project scene inheritance and instance links. */
final class SceneComposer
{
    /** @var array<string, Scene> */
    private array $scenes = [];

    /** @param list<array{name: string, scene: Scene}> $scenes */
    public function __construct(array $scenes)
    {
        foreach ($scenes as ['name' => $name, 'scene' => $scene]) {
            $this->scenes[$name] = $scene;
        }
        $resolved = [];
        foreach ($scenes as ['name' => $name]) {
            $this->validate($name, [], $resolved);
        }
    }

    private function scene(string $name): Scene
    {
        return $this->scenes[$name] ?? throw new RuntimeException('Unknown scene ' . $name . '.');
    }

    /** @internal Checks a proposed editor link before mutating the scene. */
    public function checkInstance(string $source, string $destination): void
    {
        $resolved = [];
        $this->validate($source, [$destination => true], $resolved);
    }

    /** @param array<string, true> $ancestors @param array<string, true> $resolved */
    private function validate(string $name, array $ancestors, array &$resolved): void
    {
        if (isset($ancestors[$name])) {
            throw new RuntimeException('Scene links create a cycle at ' . $name . '.');
        }
        if (isset($resolved[$name])) {
            return;
        }
        $source = $this->scene($name);
        $ancestors[$name] = true;
        if ($source->baseScene !== null) {
            $this->validate($source->baseScene, $ancestors, $resolved);
        }
        foreach ($source->authoredEntities() as $node) {
            if ($node instanceof SceneInstance3D) {
                $this->validate($node->sourceScene, $ancestors, $resolved);
            }
        }
        $resolved[$name] = true;
    }

    /** Refreshes generated nodes while retaining the editable nodes and their object identity. */
    public function preview(string $name): void
    {
        $scene = $this->scene($name);
        foreach (iterator_to_array($scene->entities(), false) as $node) {
            if ($node->originScene !== null && $node->parent()?->originScene === null) {
                $scene->remove($node);
            }
        }
        if ($scene->baseScene !== null) {
            $this->append($scene->baseScene, $scene, null, true);
        }
        foreach (iterator_to_array($scene->authoredEntities(), false) as $node) {
            if ($node instanceof SceneInstance3D) {
                $this->append($node->sourceScene, $scene, $node, true);
            }
        }
    }

    /** @param SplObjectStorage<Entity, Entity>|null $sourceNodes Optional map from copies to their authored nodes. */
    public function materialize(string $name, ?SplObjectStorage $sourceNodes = null): Scene
    {
        $source = $this->scene($name);
        $scene = new Scene();
        $scene->cameraPosition = $source->cameraPosition->copy();
        $scene->cameraTarget = $source->cameraTarget->copy();
        $scene->gravity = $source->gravity->copy();
        $scene->lighting = $source->lighting === null ? null : clone $source->lighting;
        $scene->firstPerson = $source->firstPerson;
        $scene->overlayTheme = $source->overlayTheme === null ? null : clone $source->overlayTheme;
        $scene->status = $source->status;
        $scene->effectTime = 0.0;
        $camera = $this->append($name, $scene, null, false, $sourceNodes);
        if ($camera === null) {
            foreach ($scene->entities() as $node) {
                if ($node instanceof Camera) {
                    $camera = $node;
                    break;
                }
            }
        }
        $scene->setActiveCamera($camera);

        return $scene;
    }

    public function instantiate(string $source, string $name, Scene $target, ?Entity $parent = null): SceneInstance3D
    {
        $this->scene($source);
        if ($parent !== null && !$target->contains($parent)) {
            throw new InvalidArgumentException('Add the parent to the scene first.');
        }
        $instance = new SceneInstance3D($source, $name);
        $target->add($instance);
        try {
            if ($parent !== null) {
                $target->reparent($instance, $parent);
            }
            $this->append($source, $target, $instance, true);
        } catch (Throwable $exception) {
            $target->remove($instance);
            throw $exception;
        }
        return $instance;
    }

    private function append(string $name, Scene $target, ?Entity $root, bool $generated, ?SplObjectStorage $sourceNodes = null): ?Camera
    {
        $source = $this->scene($name);
        $camera = $source->baseScene === null ? null : $this->append($source->baseScene, $target, $root, true, $sourceNodes);
        $nodes = iterator_to_array($source->authoredEntities(), false);
        $copies = [];
        foreach ($nodes as $node) {
            $copy = clone $node;
            $copy->attachTo(null);
            $copy->originScene = $generated ? $name : null;
            TransformSnapshot::capture($node)->applyTo($copy);
            $target->add($copy);
            $copies[spl_object_id($node)] = $copy;
            if ($sourceNodes !== null) {
                $sourceNodes[$copy] = $node;
            }
            if ($node === $source->activeCamera() && $copy instanceof Camera) {
                $camera = $copy;
            }
        }
        foreach ($nodes as $node) {
            $copy = $copies[spl_object_id($node)];
            $parent = $node->parent();
            if ($parent !== null) {
                $target->reparent($copy, $copies[spl_object_id($parent)] ?? throw new RuntimeException('A local node has a generated parent.'));
            } elseif ($root !== null) {
                $target->reparent($copy, $root);
            }
            if ($node instanceof SceneInstance3D) {
                $this->append($node->sourceScene, $target, $copy, true, $sourceNodes);
            }
        }

        return $camera;
    }
}
