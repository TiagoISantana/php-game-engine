<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use GL\Math\Mat4;
use GL\Math\Vec3;

/** An axis-aligned box. */
final class Bounds3D
{
    public const AXES = ['x', 'y', 'z'];
    public const EDGES = [
        [0, 1], [1, 2], [2, 3], [3, 0], [4, 5], [5, 6], [6, 7], [7, 4],
        [0, 4], [1, 5], [2, 6], [3, 7],
    ];

    public function __construct(public readonly Vec3 $minimum, public readonly Vec3 $maximum)
    {
    }

    public static function forNode(Entity $node): self
    {
        return self::transformedBox($node->mesh?->minimum ?? [-1.0, -1.0, -1.0],
            $node->mesh?->maximum ?? [1.0, 1.0, 1.0], $node->modelMatrix());
    }

    public static function forMesh(Mesh $mesh, Mat4 $matrix): self
    {
        return self::transformedBox($mesh->minimum, $mesh->maximum, $matrix);
    }

    /** @param iterable<self> $boxes */
    public static function enclosing(iterable $boxes): ?self
    {
        $minimum = [INF, INF, INF];
        $maximum = [-INF, -INF, -INF];
        foreach ($boxes as $box) {
            foreach (self::AXES as $index => $axis) {
                $minimum[$index] = min($minimum[$index], $box->minimum->{$axis});
                $maximum[$index] = max($maximum[$index], $box->maximum->{$axis});
            }
        }
        return $minimum[0] === INF ? null : new self(new Vec3(...$minimum), new Vec3(...$maximum));
    }

    /** @param array{float, float, float} $minimum @param array{float, float, float} $maximum */
    private static function transformedBox(array $minimum, array $maximum, Mat4 $matrix): self
    {
        [$minX, $minY, $minZ] = $minimum;
        [$maxX, $maxY, $maxZ] = $maximum;
        // The PHP-GLFW matrix rows expose each local axis in world coordinates.
        $x = $matrix->row(0);
        $y = $matrix->row(1);
        $z = $matrix->row(2);
        $offset = $matrix->row(3);
        $low = $high = [];
        foreach (self::AXES as $axis) {
            $ax = $x->{$axis} * $minX;
            $bx = $x->{$axis} * $maxX;
            $ay = $y->{$axis} * $minY;
            $by = $y->{$axis} * $maxY;
            $az = $z->{$axis} * $minZ;
            $bz = $z->{$axis} * $maxZ;
            $low[] = $offset->{$axis} + min($ax, $bx) + min($ay, $by) + min($az, $bz);
            $high[] = $offset->{$axis} + max($ax, $bx) + max($ay, $by) + max($az, $bz);
        }
        return new self(new Vec3(...$low), new Vec3(...$high));
    }

    /** @return list<Vec3> */
    public function corners(): array
    {
        $corners = [];
        foreach (Mesh::CUBE_CORNERS as [$x, $y, $z]) {
            $corners[] = new Vec3(
                $x < 0 ? $this->minimum->x : $this->maximum->x,
                $y < 0 ? $this->minimum->y : $this->maximum->y,
                $z < 0 ? $this->minimum->z : $this->maximum->z,
            );
        }

        return $corners;
    }

    public function translated(Vec3 $offset): self
    {
        return new self($this->minimum + $offset, $this->maximum + $offset);
    }

    public function transformed(Mat4 $matrix): self
    {
        return self::transformedBox([$this->minimum->x, $this->minimum->y, $this->minimum->z],
            [$this->maximum->x, $this->maximum->y, $this->maximum->z], $matrix);
    }

    public function swept(Vec3 $motion): self
    {
        return new self(
            $this->minimum + new Vec3(min(0.0, $motion->x), min(0.0, $motion->y), min(0.0, $motion->z)),
            $this->maximum + new Vec3(max(0.0, $motion->x), max(0.0, $motion->y), max(0.0, $motion->z)),
        );
    }

    /** Inclusive broad-phase test, including bounds of flat surfaces. */
    public function intersects(self $other): bool
    {
        foreach (self::AXES as $axis) {
            if ($this->minimum->{$axis} > $other->maximum->{$axis} || $other->minimum->{$axis} > $this->maximum->{$axis}) {
                return false;
            }
        }
        return true;
    }

    public function overlaps(self $other): bool
    {
        foreach (self::AXES as $axis) {
            if ($this->minimum->{$axis} >= $other->maximum->{$axis} || $other->minimum->{$axis} >= $this->maximum->{$axis}) {
                return false;
            }
        }

        return true;
    }

    public function hasVolume(): bool
    {
        foreach (self::AXES as $axis) {
            if (!is_finite($this->minimum->{$axis}) || !is_finite($this->maximum->{$axis})
                || $this->minimum->{$axis} >= $this->maximum->{$axis}) {
                return false;
            }
        }

        return true;
    }

    /** Entry parameter for a segment from $origin to $origin + $direction. */
    public function rayEntry(Vec3 $origin, Vec3 $direction): ?float
    {
        return $this->intersectSegment($origin, $direction)[0] ?? null;
    }

    /** @return array{float, ?string, int}|null Entry fraction, normal axis, and normal sign. */
    public function intersectSegment(Vec3 $origin, Vec3 $direction): ?array
    {
        $near = 0.0;
        $far = 1.0;
        $normalAxis = null;
        $normalSign = 0;
        foreach (self::AXES as $axis) {
            $offset = $origin->{$axis};
            $step = $direction->{$axis};
            $minimum = $this->minimum->{$axis};
            $maximum = $this->maximum->{$axis};
            if ($step === 0.0) {
                if ($offset < $minimum || $offset > $maximum) {
                    return null;
                }
                continue;
            }
            $first = ($minimum - $offset) / $step;
            $second = ($maximum - $offset) / $step;
            $entry = min($first, $second);
            if ($entry > $near || ($entry === $near && $normalAxis === null)) {
                $near = $entry;
                $normalAxis = $axis;
                $normalSign = $step > 0.0 ? -1 : 1;
            }
            $far = min($far, max($first, $second));
            if ($near > $far) {
                return null;
            }
        }

        return [$near, $normalAxis, $normalSign];
    }
}
