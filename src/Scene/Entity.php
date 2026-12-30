<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use Closure;
use GameEngine\Gameplay\VisualRule;
use GL\Math\Mat4;
use GL\Math\Vec3;
use GL\Math\Vec4;
use InvalidArgumentException;

class Entity
{
    private ?Scene $scene = null;
    private ?Entity $parent = null;
    private ?Mat4 $worldTransform = null;
    private array $worldTransformInputs = [];
    private int $transformRevision = 0;
    /** @var array<string, true> */
    private array $groups = [];
    /** @var array<string, list<Closure>> */
    private array $signals = [];
    /** @var list<VisualRule> */
    private array $visualRules = [];

    public Vec3 $position;
    public Vec3 $rotation;
    public Vec3 $scale;
    /** Absolute path to an attached PHP script. */
    public ?string $scriptPath = null;
    public ?string $scriptSource = null;
    public ?Material3D $material = null;
    /** @internal Source scene for a materialized child. */
    public ?string $originScene = null;

    public function __construct(
        public readonly ?Mesh $mesh,
        public readonly string $name = 'Object',
    ) {
        $this->position = new Vec3(0, 0, 0);
        $this->rotation = new Vec3(0, 0, 0);
        $this->scale = new Vec3(1, 1, 1);
    }

    public function modelMatrix(): Mat4
    {
        return $this->resolvedModelMatrix()->copy();
    }

    /** @internal Changes when this node's local transform or an ancestor's transform changes. */
    public function transformRevision(): int
    {
        $this->resolvedModelMatrix();
        return $this->transformRevision;
    }

    /** The cached matrix is read-only to callers. */
    private function resolvedModelMatrix(): Mat4
    {
        $parent = $this->parent?->resolvedModelMatrix();
        // Scripts and gizmos can assign vectors or edit their components in place.
        $inputs = [$parent, $this->position->x, $this->position->y, $this->position->z,
            $this->rotation->x, $this->rotation->y, $this->rotation->z,
            $this->scale->x, $this->scale->y, $this->scale->z];
        if ($this->worldTransform === null || $inputs !== $this->worldTransformInputs) {
            $local = $this->localMatrix();
            $this->worldTransform = $parent === null ? $local : $parent * $local;
            $this->worldTransformInputs = $inputs;
            ++$this->transformRevision;
        }
        return $this->worldTransform;
    }

    public function localMatrix(): Mat4
    {
        $model = new Mat4();
        $model->translate($this->position);
        $this->applyRotation($model);
        $model->scale($this->scale);

        return $model;
    }

    /** Returns the world-to-local matrix for an invertible transform. */
    public function inverseModelMatrix(): ?Mat4
    {
        // Matrix multiplication can round a singular ancestor's determinant away from zero.
        for ($node = $this; $node !== null; $node = $node->parent) {
            $scale = $node->scale;
            if ($scale->x === 0.0 || $scale->y === 0.0 || $scale->z === 0.0) {
                return null;
            }
        }
        $model = $this->resolvedModelMatrix();
        $determinant = $model->determinant();

        return $determinant !== 0.0 && is_finite($determinant) ? Mat4::inverted($model) : null;
    }

    public function parent(): ?Entity
    {
        return $this->parent;
    }

    protected function attachedScene(): ?Scene
    {
        return $this->scene;
    }

    public function hasScript(): bool
    {
        return $this->scriptSource !== null || $this->scriptPath !== null;
    }

    /** @return list<VisualRule> */
    public function visualRules(): array
    {
        return $this->visualRules;
    }

    /** @param list<VisualRule> $rules */
    public function setVisualRules(array $rules): void
    {
        foreach ($rules as $rule) {
            if (!$rule instanceof VisualRule) {
                throw new InvalidArgumentException('Expected a visual event rule.');
            }
        }
        $this->visualRules = array_values($rules);
    }

    public function addToGroup(string $group): void
    {
        if (trim($group) === '') {
            throw new InvalidArgumentException('Group names must be nonempty.');
        }
        $this->groups['group:' . $group] = true;
    }

    public function removeFromGroup(string $group): void
    {
        unset($this->groups['group:' . $group]);
    }

    public function isInGroup(string $group): bool
    {
        return isset($this->groups['group:' . $group]);
    }

    /** @return list<string> */
    public function groups(): array
    {
        return array_map(static fn (string $key): string => substr($key, 6), array_keys($this->groups));
    }

    public function connect(string $signal, callable $listener): Closure
    {
        if (trim($signal) === '') {
            throw new InvalidArgumentException('Signal names must be nonempty.');
        }
        $callback = Closure::fromCallable($listener);
        if (!in_array($callback, $this->signals[$signal] ?? [], true)) {
            $this->signals[$signal][] = $callback;
        }
        return $callback;
    }

    public function disconnect(string $signal, Closure $listener): void
    {
        $callbacks = $this->signals[$signal] ?? [];
        $this->signals[$signal] = array_values(array_filter($callbacks, static fn (Closure $callback): bool => $callback !== $listener));
    }

    public function emitSignal(string $signal, mixed ...$arguments): void
    {
        foreach ($this->signals[$signal] ?? [] as $listener) {
            $listener(...$arguments);
        }
    }

    /** @internal Scene manages tree membership. */
    public function attachTo(?Scene $scene, ?Entity $parent = null): void
    {
        if ($scene !== null && $this->scene !== null && $scene !== $this->scene) {
            throw new InvalidArgumentException('Remove the node from its current scene first.');
        }
        $this->scene = $scene;
        $this->parent = $parent;
    }

    public function __clone(): void
    {
        $this->scene = null;
        $this->parent = null;
        $this->worldTransform = null;
        $this->worldTransformInputs = [];
        $this->signals = [];
    }

    public function worldPosition(): Vec3
    {
        if ($this->parent === null) {
            return $this->position->copy();
        }
        $parent = $this->parent->resolvedModelMatrix();
        $point = $parent * new Vec4($this->position->x, $this->position->y, $this->position->z, 1.0);

        return new Vec3($point->x, $point->y, $point->z);
    }

    /** Returns whether the world position could be applied. */
    public function setWorldPosition(Vec3 $position): bool
    {
        if ($this->parent === null) {
            $this->position = $position;
            return true;
        }
        $inverse = $this->parent->inverseModelMatrix();
        if ($inverse === null) {
            return false;
        }
        $point = $inverse * new Vec4($position->x, $position->y, $position->z, 1.0);
        $this->position = new Vec3($point->x, $point->y, $point->z);

        return true;
    }

    public function rotationMatrix(): Mat4
    {
        $matrix = new Mat4();
        $this->applyRotation($matrix);

        return $matrix;
    }

    public function worldRotationMatrix(): Mat4
    {
        $local = $this->rotationMatrix();
        if ($this->parent === null) {
            return $local;
        }
        $parent = $this->parent->worldRotationMatrix();

        return $parent * $local;
    }

    public function setWorldRotationMatrix(Mat4 $rotation): void
    {
        if ($this->parent !== null) {
            $inverse = Mat4::inverted($this->parent->worldRotationMatrix());
            $rotation = $inverse * $rotation;
        }
        $this->setRotationMatrix($rotation);
    }

    public function setRotationMatrix(Mat4 $rotation): void
    {
        $x = $rotation * new Vec4(1, 0, 0, 0);
        $y = $rotation * new Vec4(0, 1, 0, 0);
        $z = $rotation * new Vec4(0, 0, 1, 0);

        // Recover the XYZ Euler angles, including when the Y rotation reaches 90 degrees.
        $cosY = hypot($x->x, $y->x);
        $angleY = atan2($z->x, $cosY);
        $this->rotation = $cosY > 0.00001
            ? new Vec3(atan2(-$z->y, $z->z), $angleY, atan2(-$y->x, $x->x))
            : new Vec3(atan2($y->z, $y->y), $angleY, 0.0);
    }

    private function applyRotation(Mat4 $matrix): void
    {
        $matrix->rotate($this->rotation->x, new Vec3(1, 0, 0));
        $matrix->rotate($this->rotation->y, new Vec3(0, 1, 0));
        $matrix->rotate($this->rotation->z, new Vec3(0, 0, 1));
    }
}
