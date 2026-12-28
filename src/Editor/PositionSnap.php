<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\Entity;
use GameEngine\Scene\Scene;
use GL\Math\Vec3;

/** @internal Snaps translations in world space against the grid or nearby mesh bounds. */
final class PositionSnap
{
    private const FACE_DISTANCE = 0.35;
    private const CONTACT_EPSILON = 0.00001;

    /** @var list<Bounds3D> */
    private array $targets = [];

    /** @param array<int, true> $excluded Object IDs omitted from surface snapping. */
    public function __construct(Scene $scene, private readonly ?float $gridStep, bool $objects, array $excluded = [])
    {
        if ($objects) {
            foreach ($scene->entities() as $node) {
                if ($node->mesh !== null && !isset($excluded[spl_object_id($node)])) {
                    $this->targets[] = Bounds3D::forNode($node);
                }
            }
        }
    }

    /** @return array{self, ?Bounds3D} The snap targets and the moving branch's bounds relative to its pivot. */
    public static function forMove(Scene $scene, Entity $node, ?float $gridStep, bool $objects): array
    {
        $excluded = $parts = [];
        $bounds = null;
        if ($objects) {
            foreach ($scene->subtree($node) as $part) {
                $excluded[spl_object_id($part)] = true;
                if ($part->mesh !== null) {
                    $parts[] = Bounds3D::forNode($part);
                }
            }
            for ($parent = $node->parent(); $parent !== null; $parent = $parent->parent()) {
                $excluded[spl_object_id($parent)] = true;
            }
            $offset = $node->worldPosition() * -1.0;
            $bounds = Bounds3D::enclosing($parts)?->translated($offset) ?? new Bounds3D(new Vec3(), new Vec3());
        }
        return [new self($scene, $gridStep, $objects, $excluded), $bounds];
    }

    /** @param list<string> $axes Axes available for this translation. */
    public function snap(Vec3 $position, array $axes, ?Bounds3D $relativeBounds): Vec3
    {
        $gridPosition = $position->copy();
        if ($this->gridStep !== null) {
            foreach ($axes as $axis) {
                $gridPosition->{$axis} = round($gridPosition->{$axis} / $this->gridStep) * $this->gridStep;
            }
        }
        if ($relativeBounds !== null && $this->targets !== []) {
            $contact = $this->nearestFace($relativeBounds->translated($position), $axes, $gridPosition - $position);
            if ($contact !== null) {
                [$axis, $distance] = $contact;
                $result = $position->copy();
                $result->{$axis} = $result->{$axis} + $distance;
                return $result;
            }
        }
        return $gridPosition;
    }

    /** @param list<string> $axes @return array{string, float}|null */
    private function nearestFace(Bounds3D $moving, array $axes, Vec3 $gridOffset): ?array
    {
        $closest = self::FACE_DISTANCE;
        $contact = null;
        $singleAxis = count($axes) === 1;
        foreach ($this->targets as $target) {
            foreach ($axes as $axis) {
                if (!self::overlapsFace($moving, $target, $axis)) {
                    continue;
                }
                foreach ([$target->minimum->{$axis} - $moving->maximum->{$axis},
                    $target->maximum->{$axis} - $moving->minimum->{$axis}] as $distance) {
                    $gap = abs($distance);
                    // A model dropped on the ground can still snap sideways to a nearby object.
                    if ($gap < $closest && ($singleAxis || $gap > self::CONTACT_EPSILON || abs($gridOffset->{$axis}) > self::CONTACT_EPSILON)) {
                        $closest = $gap;
                        $contact = [$axis, $distance];
                    }
                }
            }
        }
        return $contact;
    }

    private static function overlapsFace(Bounds3D $moving, Bounds3D $target, string $axis): bool
    {
        foreach (Bounds3D::AXES as $other) {
            if ($other !== $axis && ($moving->maximum->{$other} < $target->minimum->{$other} - self::CONTACT_EPSILON
                || $target->maximum->{$other} < $moving->minimum->{$other} - self::CONTACT_EPSILON)) {
                return false;
            }
        }
        return true;
    }
}
