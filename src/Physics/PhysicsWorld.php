<?php

declare(strict_types=1);

namespace GameEngine\Physics;

use GameEngine\Scene\Area3D;
use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\CollisionShape;
use GameEngine\Scene\PhysicsBody3D;
use GameEngine\Scene\RigidBody3D;
use GameEngine\Scene\Scene;
use GameEngine\Scene\StaticBody3D;
use GL\Math\Vec3;

/** Fixed-step linear simulation of boxes, static triangle surfaces, and trigger overlaps. */
final class PhysicsWorld
{
    private const STEP = 1.0 / 60.0;
    private const FRICTION = 0.45;
    private const MAX_CONTACTS = 48;
    private const SEPARATION = 0.00005;

    private float $accumulator = 0.0;
    private ?Scene $activeScene = null;

    public function reset(): void
    {
        $this->accumulator = 0.0;
        $this->activeScene = null;
    }

    public function advance(Scene $scene, float $deltaTime): void
    {
        if ($scene !== $this->activeScene) {
            $this->accumulator = 0.0;
            $this->activeScene = $scene;
        }
        if ($deltaTime <= 0.0 || !is_finite($deltaTime)) {
            return;
        }
        $this->accumulator += $deltaTime;
        while ($this->accumulator >= self::STEP) {
            $this->accumulator -= self::STEP;
            $this->step($scene);
        }
    }

    private function step(Scene $scene): void
    {
        $areas = [];
        $bodies = [];
        $moving = [];
        foreach ($scene->tree() as [$node]) {
            if ($node instanceof Area3D) {
                $areas[] = $node;
            } elseif ($node instanceof PhysicsBody3D) {
                if ($node instanceof StaticBody3D && $node->collisionShape === CollisionShape::Mesh) {
                    $triangles = TriangleCollider::forBody($node);
                    if ($triangles !== null) {
                        $bodies[] = new BodyState($node, $triangles->bounds, $node->worldPosition(), new Vec3(0, 0, 0), 0.0, 0.0, $triangles);
                    }
                } else {
                    $bounds = $node->collisionBounds();
                    if ($bounds->hasVolume()) {
                        $state = self::capture($node, $bounds, $scene->gravity);
                        if ($state->inverseMass > 0.0) {
                            $moving[] = count($bodies);
                        }
                        $bodies[] = $state;
                    }
                }
            }
        }

        $remaining = self::STEP;
        for ($iteration = 0; $moving !== [] && $iteration < self::MAX_CONTACTS && $remaining > 0.0; ++$iteration) {
            [$time, $contacts] = self::firstContacts($bodies, $moving, $remaining);
            if ($time > 0.0) {
                foreach ($moving as $index) {
                    $state = $bodies[$index];
                    $state->move($state->velocity * $time);
                }
                $remaining -= $time;
            }
            self::resolveIndependentContacts($contacts);
        }

        // Apply world positions in tree order so a moving parent is already in its new pose.
        foreach ($moving as $index) {
            $state = $bodies[$index];
            $body = $state->body;
            if ($body instanceof RigidBody3D && $body->setWorldPosition($state->position)) {
                $body->linearVelocity = $state->velocity;
            }
        }

        foreach ($areas as $area) {
            if ($this->activeScene !== $scene) {
                break;
            }
            if ($scene->contains($area)) {
                $area->updateOverlaps(self::overlaps($scene, $area, $bodies));
            }
        }
    }

    private static function capture(PhysicsBody3D $body, Bounds3D $bounds, Vec3 $gravity): BodyState
    {
        $position = $body->worldPosition();
        $parent = $body->parent();
        if (!$body instanceof RigidBody3D || ($parent !== null && $parent->inverseModelMatrix() === null)) {
            return new BodyState($body, $bounds, $position, new Vec3(0, 0, 0), 0.0, 0.0);
        }

        $velocity = $body->linearVelocity + $gravity * ($body->gravityScale * self::STEP);

        return new BodyState($body, $bounds, $position, $velocity, 1.0 / max(0.001, $body->mass), max(0.0, min(1.0, $body->bounce)));
    }

    /**
     * @param list<BodyState> $bodies
     * @param list<int> $moving Indices of bodies with nonzero inverse mass.
     * @return array{float, list<array{BodyState, BodyState, Vec3, float}>}
     */
    private static function firstContacts(array $bodies, array $moving, float $remaining): array
    {
        $contacts = [];
        $earliest = $remaining;
        $count = count($bodies);
        $movingCount = count($moving);
        $swept = [];
        foreach ($moving as $index) {
            $state = $bodies[$index];
            $swept[$index] = $state->bounds->swept($state->velocity * $remaining);
        }
        $nextMoving = 0;
        for ($a = 0; $a < $count; ++$a) {
            $first = $bodies[$a];
            $dynamic = isset($swept[$a]);
            if ($dynamic) {
                ++$nextMoving;
            }
            // Preserve pair order while skipping pairs of static bodies.
            $end = $dynamic ? $count : $movingCount;
            $region = $swept[$a] ?? $first->bounds;
            for ($next = $dynamic ? $a + 1 : $nextMoving; $next < $end; ++$next) {
                $b = $dynamic ? $next : $moving[$next];
                $second = $bodies[$b];
                if ((!$first->body->scans($second->body) && !$second->body->scans($first->body))
                    || !$region->intersects($swept[$b] ?? $second->bounds)) {
                    continue;
                }
                $contact = self::contact($first, $second, $earliest);
                if ($contact === null) {
                    continue;
                }
                [$time, $normal, $depth] = $contact;
                if ($time < $earliest) {
                    $earliest = $time;
                    $contacts = [];
                }
                $contacts[] = [$first, $second, $normal, $depth];
            }
        }

        return [$earliest, $contacts];
    }

    /** @return array{float, Vec3, float}|null Time, inward normal, and overlap depth. */
    private static function contact(BodyState $first, BodyState $second, float $remaining): ?array
    {
        if ($first->triangles !== null) {
            $hit = $first->triangles->sweepBox($second->bounds, $second->velocity * $remaining);
            return $hit === null ? null : [$hit->fraction * $remaining, $hit->normal, $hit->depth];
        }
        if ($second->triangles !== null) {
            $hit = $second->triangles->sweepBox($first->bounds, $first->velocity * $remaining);
            return $hit === null ? null : [$hit->fraction * $remaining, $hit->normal * -1.0, $hit->depth];
        }
        $velocity = $first->velocity - $second->velocity;
        $entry = -INF;
        $exit = INF;
        $axisOfEntry = 'x';
        $depth = INF;
        $axisOfOverlap = 'x';
        $directionOfOverlap = 1;
        foreach (Bounds3D::AXES as $axis) {
            $left = $first->bounds->maximum->{$axis} - $second->bounds->minimum->{$axis};
            $right = $second->bounds->maximum->{$axis} - $first->bounds->minimum->{$axis};
            $overlap = min($left, $right);
            if ($overlap < $depth) {
                $depth = $overlap;
                $axisOfOverlap = $axis;
                $directionOfOverlap = $left <= $right ? 1 : -1;
            }

            $speed = $velocity->{$axis};
            if ($speed === 0.0) {
                if ($overlap <= 0.0) {
                    return null;
                }
                continue;
            }
            $start = -$left / $speed;
            $end = $right / $speed;
            $near = min($start, $end);
            if ($near > $entry) {
                $entry = $near;
                $axisOfEntry = $axis;
            }
            $exit = min($exit, max($start, $end));
        }

        if ($depth > 0.0) {
            return [0.0, self::axisNormal($axisOfOverlap, $directionOfOverlap), $depth];
        }
        if ($entry < 0.0 || $entry > $remaining || $exit <= $entry) {
            return null;
        }

        return [$entry, self::axisNormal($axisOfEntry, $velocity->{$axisOfEntry} > 0.0 ? 1 : -1), 0.0];
    }

    private static function axisNormal(string $axis, int $direction): Vec3
    {
        $normal = new Vec3(0, 0, 0);
        $normal->{$axis} = $direction;
        return $normal;
    }

    /** @param list<array{BodyState, BodyState, Vec3, float}> $contacts */
    private static function resolveIndependentContacts(array $contacts): void
    {
        $affected = [];
        foreach ($contacts as [$first, $second, $normal, $depth]) {
            $firstId = spl_object_id($first);
            $secondId = spl_object_id($second);
            // Recheck contacts involving the same moving body after its pose and velocity change.
            if (isset($affected[$firstId]) || isset($affected[$secondId])) {
                continue;
            }
            self::resolve($first, $second, $normal, $depth);
            if ($first->inverseMass > 0.0) {
                $affected[$firstId] = true;
            }
            if ($second->inverseMass > 0.0) {
                $affected[$secondId] = true;
            }
        }
    }

    private static function resolve(BodyState $first, BodyState $second, Vec3 $normal, float $depth): void
    {
        $inverseMass = $first->inverseMass + $second->inverseMass;
        // A small distance between the faces absorbs rounding from the float vectors.
        $shift = $normal * (($depth + self::SEPARATION) / $inverseMass);
        if ($first->inverseMass > 0.0) {
            $first->move($shift * -$first->inverseMass);
        }
        if ($second->inverseMass > 0.0) {
            $second->move($shift * $second->inverseMass);
        }

        $relative = $first->velocity - $second->velocity;
        $closing = Vec3::dot($relative, $normal);
        if ($closing <= 0.0) {
            return;
        }
        // Suppress restitution at low impact speeds so contacts settle under gravity.
        $bounce = $closing > 0.5 ? max($first->bounce, $second->bounce) : 0.0;
        $magnitude = (1.0 + $bounce) * $closing / $inverseMass;
        $impulse = $normal * -$magnitude;
        $tangent = $relative - $normal * $closing;
        $speed = $tangent->length();
        if ($speed > 0.0) {
            $impulse = $impulse - $tangent * min(1.0 / $inverseMass, self::FRICTION * $magnitude / $speed);
        }

        $first->velocity = $first->velocity + $impulse * $first->inverseMass;
        $second->velocity = $second->velocity - $impulse * $second->inverseMass;
    }

    /** @param list<BodyState> $bodies @return array<int, PhysicsBody3D> */
    private static function overlaps(Scene $scene, Area3D $area, array $bodies): array
    {
        $areaBounds = Bounds3D::forNode($area);
        $overlapping = [];
        if (!$areaBounds->hasVolume()) {
            return $overlapping;
        }
        foreach ($bodies as $state) {
            $body = $state->body;
            if (!$scene->contains($body) || !$area->scans($body)) {
                continue;
            }
            if ($state->triangles !== null) {
                $intersects = $state->triangles->overlapsBox($areaBounds);
            } else {
                $bodyBounds = $body->collisionBounds();
                $intersects = $bodyBounds->hasVolume() && $areaBounds->overlaps($bodyBounds);
            }
            if ($intersects) {
                $overlapping[spl_object_id($body)] = $body;
            }
        }

        return $overlapping;
    }
}
