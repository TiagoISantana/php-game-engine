<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use InvalidArgumentException;

/** A mesh node with camera-distance visibility and optional LOD meshes. */
final class MeshInstance3D extends Entity
{
    public float $visibilityRangeBegin = 0.0;
    public float $visibilityRangeEnd = 0.0;
    /** @var list<array{float, Mesh}> */
    private array $lods = [];

    public function __construct(Mesh $mesh, string $name = 'MeshInstance3D')
    {
        parent::__construct($mesh, $name);
    }

    public function addLod(float $distance, Mesh $mesh): void
    {
        if (!is_finite($distance) || $distance <= 0.0) {
            throw new InvalidArgumentException('An LOD distance must be positive and finite.');
        }
        foreach ($this->lods as $index => [$threshold]) {
            if ($threshold >= $distance) {
                array_splice($this->lods, $index, $threshold === $distance ? 1 : 0, [[$distance, $mesh]]);
                return;
            }
        }
        $this->lods[] = [$distance, $mesh];
    }

    /** @return list<array{float, Mesh}> */
    public function lods(): array
    {
        return $this->lods;
    }

    /** @param list<array{float, Mesh}> $levels */
    public function setLods(array $levels): void
    {
        $draft = new self($this->mesh);
        foreach ($levels as [$distance, $mesh]) {
            $draft->addLod($distance, $mesh);
        }
        $this->lods = $draft->lods;
    }

    public function visibleAtDistance(float $distance): bool
    {
        return $distance >= $this->visibilityRangeBegin && ($this->visibilityRangeEnd <= 0.0 || $distance < $this->visibilityRangeEnd);
    }

    public function meshAtDistance(float $distance): ?Mesh
    {
        if (!$this->visibleAtDistance($distance)) {
            return null;
        }
        $mesh = $this->mesh;
        foreach ($this->lods as [$threshold, $lod]) {
            if ($distance < $threshold) {
                break;
            }
            $mesh = $lod;
        }
        return $mesh;
    }
}
