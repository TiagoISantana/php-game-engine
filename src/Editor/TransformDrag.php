<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Rendering\ViewportProjection;
use GameEngine\Scene\Entity;
use GameEngine\Scene\TransformSnapshot;
use GL\Math\Mat4;
use GL\Math\Vec3;

/** @internal Applies a gizmo drag relative to the transform at the time of the press. */
final class TransformDrag
{
    private const MIN_SCALE = 0.01;

    public readonly TransformSnapshot $initial;
    private bool $moved = false;

    /** @param Closure(ViewportProjection, float, float): void $update */
    private function __construct(
        public readonly Entity $entity,
        public readonly string $handle,
        private readonly float $startX,
        private readonly float $startY,
        private readonly Closure $update,
    ) {
        $this->initial = TransformSnapshot::capture($entity);
    }

    /** @param (Closure(Vec3): Vec3)|null $snapPosition */
    public static function begin(
        Entity $entity,
        TransformGizmo $gizmo,
        ViewportProjection $viewport,
        string $handle,
        float $x,
        float $y,
        ?Closure $snapPosition = null,
    ): ?self {
        if ($handle === 'uniform') {
            $scale = $entity->scale->copy();
            $minimumFactor = 0.0;
            foreach ([$scale->x, $scale->y, $scale->z] as $axisScale) {
                if ($axisScale !== 0.0) {
                    $minimumFactor = max($minimumFactor, self::MIN_SCALE / abs($axisScale));
                }
            }

            return new self($entity, $handle, $x, $y, static function (ViewportProjection $viewport, float $cursorX, float $cursorY) use ($entity, $scale, $minimumFactor, $x, $y): void {
                $factor = max($minimumFactor, 1.0 + ($cursorX - $x - ($cursorY - $y)) / 120.0);
                $entity->scale = $scale * $factor;
            });
        }

        $parent = $entity->parent();
        if ($gizmo->mode === TransformMode::Move && $parent !== null && $parent->inverseModelMatrix() === null) {
            return null;
        }
        $origin = $entity->worldPosition();
        $axis = $gizmo->direction($handle);
        if ($gizmo->mode === TransformMode::Rotate) {
            return self::beginRotation($entity, $gizmo, $viewport, $handle, $origin, $axis, $x, $y);
        }

        // The drag plane contains the axis and faces the press ray as directly as possible.
        [, $rayDirection] = $viewport->ray($x, $y);
        $normal = $rayDirection - $axis * Vec3::dot($rayDirection, $axis);
        if ($normal->length() < 0.0001) {
            return null;
        }
        $normal->normalize();
        $start = self::planeOffset($viewport, $origin, $normal, $x, $y);
        if ($start === null) {
            return null;
        }

        $anchor = Vec3::dot($start, $axis);
        $scale = $entity->scale->copy();
        $length = $gizmo->length();
        $mode = $gizmo->mode;

        return new self($entity, $handle, $x, $y, static function (ViewportProjection $viewport, float $x, float $y) use ($entity, $origin, $normal, $anchor, $axis, $scale, $length, $mode, $handle, $snapPosition): void {
            $offset = self::planeOffset($viewport, $origin, $normal, $x, $y);
            if ($offset === null) {
                return;
            }

            $distance = Vec3::dot($offset, $axis) - $anchor;
            if ($mode === TransformMode::Move) {
                $position = $origin + $axis * $distance;
                $entity->setWorldPosition($snapPosition === null ? $position : $snapPosition($position));
            } else {
                $newScale = $scale->copy();
                $newScale->{$handle} = max(self::MIN_SCALE, $scale->{$handle} * (1.0 + $distance / $length));
                $entity->scale = $newScale;
            }
        });
    }

    public function update(ViewportProjection $viewport, float $x, float $y): void
    {
        if ($x === $this->startX && $y === $this->startY) {
            if ($this->moved) {
                $this->initial->applyTo($this->entity);
                $this->moved = false;
            }
            return;
        }

        ($this->update)($viewport, $x, $y);
        $this->moved = true;
    }

    private static function beginRotation(
        Entity $entity,
        TransformGizmo $gizmo,
        ViewportProjection $viewport,
        string $handle,
        Vec3 $origin,
        Vec3 $axis,
        float $x,
        float $y,
    ): self {
        $rotation = $entity->worldRotationMatrix();
        $start = self::planeOffset($viewport, $origin, $axis, $x, $y);
        if ($start === null || $start->length() < 0.0001) {
            // When the ring is edge-on, use its projected tangent to measure the drag.
            [$anglePerX, $anglePerY] = $gizmo->ringTangent($handle, $x, $y);

            return new self($entity, $handle, $x, $y, static function (ViewportProjection $viewport, float $cursorX, float $cursorY) use ($entity, $axis, $rotation, $anglePerX, $anglePerY, $x, $y): void {
                $angle = ($cursorX - $x) * $anglePerX + ($cursorY - $y) * $anglePerY;
                self::rotate($entity, $rotation, $axis, $angle);
            });
        }

        return new self($entity, $handle, $x, $y, static function (ViewportProjection $viewport, float $x, float $y) use ($entity, $axis, $origin, $rotation, $start): void {
            $offset = self::planeOffset($viewport, $origin, $axis, $x, $y);
            if ($offset === null || $offset->length() < 0.0001) {
                return;
            }

            $cross = Vec3::cross($start, $offset);
            $angle = atan2(Vec3::dot($axis, $cross), Vec3::dot($start, $offset));
            self::rotate($entity, $rotation, $axis, $angle);
        });
    }

    private static function planeOffset(ViewportProjection $viewport, Vec3 $origin, Vec3 $normal, float $x, float $y): ?Vec3
    {
        [$rayOrigin, $rayDirection] = $viewport->ray($x, $y);
        $denominator = Vec3::dot($rayDirection, $normal);
        if (abs($denominator) < 0.0001) {
            return null;
        }

        $distance = Vec3::dot($origin - $rayOrigin, $normal) / $denominator;
        if ($distance <= 0.0 || $distance > 1.0) {
            return null;
        }

        return $rayOrigin + $rayDirection * $distance - $origin;
    }

    private static function rotate(Entity $entity, Mat4 $initial, Vec3 $axis, float $angle): void
    {
        $delta = new Mat4();
        $delta->rotate($angle, $axis);
        $entity->setWorldRotationMatrix($delta * $initial);
    }
}
