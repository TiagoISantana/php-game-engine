<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use Closure;
use GameEngine\Animation\AnimationClip;
use GL\Math\Mat4;
use GL\Math\Vec3;

/** A rig root supporting scripted modifiers and named-bone pose retargeting. */
final class Skeleton3D extends Entity
{
    /** @var list<Closure(Scene, Skeleton3D, float): void> */
    private array $modifiers = [];

    public function __construct(string $name = 'Skeleton3D')
    {
        parent::__construct(null, $name);
    }

    /** @return array<string, Bone3D> */
    public function bones(Scene $scene): array
    {
        $bones = [];
        foreach ($scene->subtree($this) as $node) {
            if (!$node instanceof Bone3D) {
                continue;
            }
            $owner = $node->parent();
            while ($owner !== null && !$owner instanceof self) {
                $owner = $owner->parent();
            }
            if ($owner === $this) {
                $bones[$node->name] = $node;
            }
        }
        return $bones;
    }

    /** Bone rest transform in skeleton space. */
    public function restMatrix(Bone3D $bone): ?Mat4
    {
        $matrix = $bone->restMatrix();
        for ($parent = $bone->parent(); $parent !== null && $parent !== $this; $parent = $parent->parent()) {
            if ($parent instanceof self) {
                return null;
            }
            $local = $parent instanceof Bone3D ? $parent->restMatrix() : $parent->localMatrix();
            $matrix = $local * $matrix;
        }
        return $parent === $this ? $matrix : null;
    }

    /** @param array<string, string> $boneMap Source bone name to target bone name. */
    public function retarget(Scene $scene, self $source, array $boneMap = []): void
    {
        $destination = $this->bones($scene);
        foreach ($source->bones($scene) as $name => $bone) {
            $target = $destination[$boneMap[$name] ?? $name] ?? null;
            if ($target === null) {
                continue;
            }
            $sourceRest = $bone->rest();
            $targetRest = $target->rest();
            $sourceBasis = AnimationClip::rotation(new Vec3(...$sourceRest['rotation']))->mat4();
            $sourceInverse = Mat4::inverted($sourceBasis);
            $delta = $sourceInverse * $bone->rotationMatrix();
            $targetBasis = AnimationClip::rotation(new Vec3(...$targetRest['rotation']))->mat4();
            $target->setRotationMatrix($targetBasis * $delta);
        }
    }

    /** @param callable(Scene, Skeleton3D, float): void $modifier */
    public function addModifier(callable $modifier): void
    {
        $this->modifiers[] = Closure::fromCallable($modifier);
    }

    /** @internal */
    public function modify(Scene $scene, float $timeStep): void
    {
        foreach ($this->modifiers as $modifier) {
            $modifier($scene, $this, $timeStep);
        }
    }

    public function __clone(): void
    {
        parent::__clone();
        $this->modifiers = [];
    }
}
