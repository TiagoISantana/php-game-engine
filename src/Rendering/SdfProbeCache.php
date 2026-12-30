<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\Entity;
use GameEngine\Scene\GlobalLighting;
use GameEngine\Scene\RigidBody3D;
use GameEngine\Scene\Scene;
use GameEngine\Scene\SkinnedMesh3D;
use Generator;
use GL\Math\Mat4;
use GL\Math\Vec3;
use WeakMap;

/** @internal Schedules field generation and directional probe batches for both renderers. */
final class SdfProbeCache
{
    public const PROBE_SIZE = 16;
    public const FACES = 6;

    private const UPDATE_INTERVAL = 0.30;
    private const BUILD_BUDGET_NS = 1_000_000;
    private const BAKE_INTERVAL = 0.12;

    private ?Scene $scene = null;
    private ?Vec3 $center = null;
    private float $range = 0.0;
    private float $requestedRange = 0.0;
    private float $checkedAt = -INF;
    private array $stamp = [];
    private ?Generator $job = null;
    /** @var WeakMap<Entity, array{int, ?Bounds3D, Mat4}> */
    private WeakMap $meshBounds;

    private bool $hasField = false;
    private array $origin = [];
    private ?array $bakedOrigin = null;
    private bool $fieldChanged = false;
    private int $face = 0;
    private ?array $pendingLights = null;
    private ?array $bakedLights = null;
    private float $bakedAt = -INF;

    public function __construct()
    {
        $this->meshBounds = new WeakMap();
    }

    /** @param list<ViewportProjection> $views */
    public static function view(array $views, ?GlobalLighting $lighting): ?ViewportProjection
    {
        if ($lighting?->enabled && $lighting->sdfgiStrength > 0.0) {
            foreach ($views as $view) {
                if ($view->kind === ViewportKind::Perspective) {
                    return $view;
                }
            }
        }
        return null;
    }

    public static function lightingStamp(GlobalLighting $lighting, Vec3 $sun, bool $shadow, array $lights): array
    {
        [$volume, $brightness] = $lighting->lightingVolume() ?? [null, 1.0];
        // The camera-dependent shadow projection changes during movement. The field recenters separately.
        return [$lights, $sun->x, $sun->y, $sun->z,
            $lighting->sunColor, $lighting->sunIntensity, $lighting->skyColor, $lighting->groundColor, $lighting->ambientIntensity,
            $shadow, $lighting->shadowDistance, $lighting->shadowStrength, $lighting->shadowSoftness,
            $volume?->minimum->x, $volume?->minimum->y, $volume?->minimum->z,
            $volume?->maximum->x, $volume?->maximum->y, $volume?->maximum->z, $brightness];
    }

    /** Returns a newly completed field to upload. The last baked probes remain live during rebuilds. */
    public function update(Scene $scene, Vec3 $eye, float $range): ?SignedDistanceField
    {
        if ($this->scene !== $scene) {
            $this->clear();
            $this->scene = $scene;
        }
        $range = max(4.0, min(40.0, $range));
        if ($this->requestedRange !== $range) {
            $this->requestedRange = $range;
            $this->checkedAt = -INF;
            $this->job = null;
        }
        $now = hrtime(true);
        if ($this->job === null && $now / 1e9 - $this->checkedAt >= self::UPDATE_INTERVAL) {
            $this->checkedAt = $now / 1e9;
            $this->job = $this->build($scene, $eye->copy(), $range);
        }
        if ($this->job === null) {
            return null;
        }

        $deadline = $now + self::BUILD_BUDGET_NS;
        while (hrtime(true) < $deadline && $this->job->valid()) {
            $this->job->next();
        }
        if ($this->job->valid()) {
            return null;
        }
        $field = $this->job->getReturn();
        $this->job = null;
        return $field;
    }

    private function build(Scene $scene, Vec3 $eye, float $range): Generator
    {
        $cellSize = $range * 2.0 / SignedDistanceField::SIZE;
        $recenter = $this->range !== $range || $this->center === null || Vec3::distance($eye, $this->center) > $range * 0.38;
        $center = $recenter
            ? new Vec3(round($eye->x / $cellSize), round($eye->y / $cellSize), round($eye->z / $cellSize)) * $cellSize
            : $this->center;
        $extent = new Vec3($range, $range, $range);
        $bounds = new Bounds3D($center - $extent, $center + $extent);
        $solids = $stamp = [];
        $visited = 0;
        foreach ($scene->entities() as $node) {
            if (++$visited % 24 === 0) {
                yield;
            }
            $mesh = $node->mesh;
            if ($mesh === null || $node instanceof SkinnedMesh3D || $node instanceof RigidBody3D || $node->isInGroup('no_sdfgi')) {
                continue;
            }
            $revision = $node->transformRevision();
            $cached = $this->meshBounds[$node] ?? null;
            if ($cached === null || $cached[0] !== $revision) {
                $model = $node->modelMatrix();
                $determinant = $model->determinant();
                $meshBounds = $determinant !== 0.0 && is_finite($determinant) ? Bounds3D::forMesh($mesh, $model) : null;
                $cached = $this->meshBounds[$node] = [$revision, $meshBounds, $model];
            }
            if (!$cached[1]?->intersects($bounds)) {
                continue;
            }
            $albedo = $node->material?->albedo ?? array_slice($mesh->vertices, 3, 3);
            $emission = $node->material?->emission ?? 0.0;
            $stamp[] = [$node, $revision, $albedo, $emission];
            $solids[] = [$mesh, $cached[2], $albedo, $emission];
        }
        if (!$recenter && $stamp === $this->stamp) {
            return null;
        }

        $field = yield from SignedDistanceField::build($solids, $bounds, $cellSize);
        $this->center = $center;
        $this->range = $range;
        $this->stamp = $stamp;
        $minimum = $bounds->minimum;
        $this->origin = [$minimum->x, $minimum->y, $minimum->z, $cellSize];
        $this->hasField = $field !== null;
        $this->fieldChanged = true;
        $this->face = 0;
        if ($field === null) {
            $this->bakedOrigin = $this->bakedLights = null;
        }
        return $field;
    }

    /** @return array{float, float, float, float} */
    public function origin(): array
    {
        return $this->origin;
    }

    /** @return array{float, float, float, float}|null */
    public function bakedOrigin(): ?array
    {
        return $this->bakedOrigin;
    }

    public function nextFace(array $lights): ?int
    {
        if (!$this->hasField) {
            return null;
        }
        if ($this->face === 0) {
            if (!$this->fieldChanged && ($lights === $this->bakedLights || hrtime(true) / 1e9 - $this->bakedAt < self::BAKE_INTERVAL)) {
                return null;
            }
            $this->pendingLights = $lights;
        }
        return $this->face;
    }

    /** Publishes the matching world origin once all faces of the new atlas have been written. */
    public function finishFace(): bool
    {
        if (++$this->face < self::FACES) {
            return false;
        }
        $this->face = 0;
        $this->fieldChanged = false;
        $this->bakedOrigin = $this->origin;
        $this->bakedLights = $this->pendingLights;
        $this->bakedAt = hrtime(true) / 1e9;
        return true;
    }

    public function clear(): void
    {
        $this->scene = null;
        $this->center = null;
        $this->checkedAt = -INF;
        $this->stamp = [];
        $this->job = null;
        $this->hasField = false;
        $this->bakedOrigin = $this->bakedLights = $this->pendingLights = null;
        $this->fieldChanged = false;
        $this->face = 0;
    }
}
