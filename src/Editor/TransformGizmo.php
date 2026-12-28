<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use GameEngine\Rendering\ViewportKind;
use GameEngine\Rendering\ViewportProjection;
use GameEngine\Scene\Entity;
use GL\Math\Vec3;
use GL\Math\Vec4;
use GL\VectorGraphics\VGContext;

/** @internal Screen geometry and hit testing for the active transform tool. */
final class TransformGizmo
{
    private const AXES = [
        'x' => [1, 0, 0],
        'y' => [0, 1, 0],
        'z' => [0, 0, 1],
    ];
    private const RING_BASES = ['x' => ['y', 'z'], 'y' => ['z', 'x'], 'z' => ['x', 'y']];
    private const RING_SEGMENTS = 64;
    private const COLORS = [
        'x' => [247, 73, 66, 255],
        'y' => [121, 217, 63, 255],
        'z' => [69, 153, 250, 255],
        'uniform' => [220, 225, 233, 255],
    ];

    /** @var array{float, float}|null */
    private readonly ?array $origin;
    /** @var array<string, Vec3> */
    private array $directions = [];
    /** @var array<string, list<array{float, float}>> */
    private array $handles = [];
    private float $length = 0.0;

    public function __construct(ViewportProjection $viewport, Entity $entity, public readonly TransformMode $mode)
    {
        $pivot = $entity->worldPosition();
        $this->origin = $viewport->project($pivot);
        if ($this->origin === null) {
            return;
        }

        [$originX, $originY] = $this->origin;
        $orientation = $mode === TransformMode::Scale ? $entity->modelMatrix() : null;
        $longest = 0.0;
        foreach (self::AXES as $axis => [$x, $y, $z]) {
            $direction = new Vec3($x, $y, $z);
            if ($orientation !== null) {
                $rotated = $orientation * new Vec4($x, $y, $z, 0.0);
                $direction = new Vec3($rotated->x, $rotated->y, $rotated->z);
                if ($direction->length() < 0.000001) {
                    continue;
                }
                $direction->normalize();
            }
            $this->directions[$axis] = $direction;
            $point = $viewport->project($pivot + $direction);
            if ($point !== null) {
                $longest = max($longest, hypot($point[0] - $originX, $point[1] - $originY));
            }
        }
        if ($longest < 0.001) {
            return;
        }

        // Keep the handles legible within a single pane of the four-view layout.
        $screenLength = min(96.0, max(24.0, min($viewport->bounds->width, $viewport->bounds->height) * 0.34));
        $this->length = $screenLength / $longest;
        foreach ($this->directions as $axis => $direction) {
            if ($mode === TransformMode::Rotate) {
                if ($viewport->kind !== ViewportKind::Perspective && $axis !== ['x', 'y', 'z'][$viewport->kind->gridNormalAxis()]) {
                    continue;
                }
                $ring = $this->projectRing($viewport, $pivot, $axis);
                if ($ring !== []) {
                    $this->handles[$axis] = $ring;
                }
            } else {
                $tip = $viewport->project($pivot + $direction * $this->length);
                if ($tip !== null && hypot($tip[0] - $originX, $tip[1] - $originY) >= 16.0) {
                    $this->handles[$axis] = [$this->origin, $tip];
                }
            }
        }
    }

    public function direction(string $axis): Vec3
    {
        return $this->directions[$axis];
    }

    public function length(): float
    {
        return $this->length;
    }

    public function handleAt(float $x, float $y): ?string
    {
        if ($this->origin === null || $this->handles === []) {
            return null;
        }

        $fromCenter = hypot($x - $this->origin[0], $y - $this->origin[1]);
        if ($this->mode === TransformMode::Scale && $fromCenter <= 9.0) {
            return 'uniform';
        }
        if ($this->mode !== TransformMode::Rotate && $fromCenter < 10.0) {
            return null;
        }

        $closest = 8.0;
        $handle = null;
        foreach ($this->handles as $axis => $points) {
            [$distance] = self::closestSegment($points, $x, $y);
            if ($distance <= $closest) {
                $closest = $distance;
                $handle = $axis;
            }
        }

        return $handle;
    }

    /** @return array{float, float} Signed angle per pixel along the nearest ring segment. */
    public function ringTangent(string $axis, float $x, float $y): array
    {
        [, $dx, $dy] = self::closestSegment($this->handles[$axis], $x, $y);
        $factor = (2.0 * M_PI / self::RING_SEGMENTS) / max(16.0, $dx * $dx + $dy * $dy);

        return [$dx * $factor, $dy * $factor];
    }

    public function draw(VGContext $context, ?string $highlighted): void
    {
        if ($this->origin === null || $this->handles === []) {
            return;
        }

        $context->lineCap(VGContext::LINECAP_ROUND);
        foreach ($this->handles as $axis => $points) {
            $color = $axis === $highlighted ? [255, 220, 91, 255] : self::COLORS[$axis];
            if ($this->mode === TransformMode::Rotate) {
                $context->beginPath();
                $context->moveTo(...$points[0]);
                foreach (array_slice($points, 1) as $point) {
                    $context->lineTo(...$point);
                }
                $context->closePath();
                self::strokeHandle($context, $color);
            } else {
                $this->drawStem($context, $points[1], $color);
            }
        }

        [$x, $y] = $this->origin;
        $context->beginPath();
        if ($this->mode === TransformMode::Scale) {
            $context->rect($x - 5.0, $y - 5.0, 10.0, 10.0);
        } else {
            $context->circle($x, $y, 4.0);
        }
        self::fillHandle($context, $highlighted === 'uniform' ? [255, 220, 91, 255] : self::COLORS['uniform']);
    }

    /** @return list<array{float, float}> */
    private function projectRing(ViewportProjection $viewport, Vec3 $pivot, string $axis): array
    {
        [$first, $second] = self::RING_BASES[$axis];
        $u = $this->directions[$first] * $this->length;
        $v = $this->directions[$second] * $this->length;
        $points = [];
        for ($step = 0; $step <= self::RING_SEGMENTS; ++$step) {
            $angle = 2.0 * M_PI * $step / self::RING_SEGMENTS;
            $point = $viewport->project($pivot + $u * cos($angle) + $v * sin($angle));
            if ($point === null) {
                return [];
            }
            $points[] = $point;
        }

        return $points;
    }

    /** @param list<array{float, float}> $points @return array{float, float, float} Distance and segment vector. */
    private static function closestSegment(array $points, float $x, float $y): array
    {
        $result = [INF, 0.0, 0.0];
        $count = count($points);
        for ($i = 1; $i < $count; ++$i) {
            [$ax, $ay] = $points[$i - 1];
            [$bx, $by] = $points[$i];
            $dx = $bx - $ax;
            $dy = $by - $ay;
            $lengthSquared = $dx * $dx + $dy * $dy;
            if ($lengthSquared < 0.0001) {
                continue;
            }
            $t = max(0.0, min(1.0, (($x - $ax) * $dx + ($y - $ay) * $dy) / $lengthSquared));
            $distance = hypot($x - $ax - $t * $dx, $y - $ay - $t * $dy);
            if ($distance < $result[0]) {
                $result = [$distance, $dx, $dy];
            }
        }

        return $result;
    }

    /** @param array{float, float} $tip @param array{int, int, int, int} $color */
    private function drawStem(VGContext $context, array $tip, array $color): void
    {
        [$originX, $originY] = $this->origin;
        [$tipX, $tipY] = $tip;
        $length = hypot($tipX - $originX, $tipY - $originY);
        $dx = ($tipX - $originX) / $length;
        $dy = ($tipY - $originY) / $length;
        $baseX = $tipX - 13.0 * $dx;
        $baseY = $tipY - 13.0 * $dy;

        $context->beginPath();
        $context->moveTo($originX, $originY);
        if ($this->mode === TransformMode::Scale) {
            $context->lineTo($tipX, $tipY);
        } else {
            $context->lineTo($baseX + $dx, $baseY + $dy);
        }
        self::strokeHandle($context, $color);

        $context->beginPath();
        if ($this->mode === TransformMode::Scale) {
            $context->rect($tipX - 5.0, $tipY - 5.0, 10.0, 10.0);
        } else {
            $context->moveTo($tipX, $tipY);
            $context->lineTo($baseX - 5.0 * $dy, $baseY + 5.0 * $dx);
            $context->lineTo($baseX + 5.0 * $dy, $baseY - 5.0 * $dx);
            $context->closePath();
        }
        self::fillHandle($context, $color);
    }

    /** @param array{int, int, int, int} $color */
    private static function strokeHandle(VGContext $context, array $color): void
    {
        $context->strokeWidth(5.0);
        $context->strokeColori(20, 23, 29, 255);
        $context->stroke();
        $context->strokeWidth(3.0);
        $context->strokeColori(...$color);
        $context->stroke();
    }

    /** @param array{int, int, int, int} $color */
    private static function fillHandle(VGContext $context, array $color): void
    {
        $context->strokeWidth(2.0);
        $context->strokeColori(20, 23, 29, 255);
        $context->stroke();
        $context->fillColori(...$color);
        $context->fill();
    }
}
