<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use GameEngine\Animation\AnimationClip;
use GL\Math\Mat4;
use GL\Math\Vec3;
use InvalidArgumentException;

/** A transform in a skeleton with a separate bind pose. */
final class Bone3D extends Entity
{
    /** @var array{position: array, rotation: array, scale: array} */
    private array $rest;

    public function __construct(string $name = 'Bone3D', ?array $rest = null)
    {
        parent::__construct(null, $name);
        $this->setRest($rest ?? $this->pose());
        $this->position = new Vec3(...$this->rest['position']);
        $this->rotation = new Vec3(...$this->rest['rotation']);
        $this->scale = new Vec3(...$this->rest['scale']);
    }

    public function rest(): array
    {
        return $this->rest;
    }

    public function pose(): array
    {
        return [
            'position' => [$this->position->x, $this->position->y, $this->position->z],
            'rotation' => [$this->rotation->x, $this->rotation->y, $this->rotation->z],
            'scale' => [$this->scale->x, $this->scale->y, $this->scale->z],
        ];
    }

    public function setRest(array $rest): void
    {
        foreach (['position', 'rotation', 'scale'] as $property) {
            if (!AnimationClip::vector($rest[$property] ?? null)) {
                throw new InvalidArgumentException('A bone rest pose needs position, rotation, and scale vectors.');
            }
        }
        $this->rest = $rest;
    }

    public function restMatrix(): Mat4
    {
        $matrix = new Mat4();
        $matrix->translate(new Vec3(...$this->rest['position']));
        $rotation = AnimationClip::rotation(new Vec3(...$this->rest['rotation']))->mat4();
        $matrix = $matrix * $rotation;
        $matrix->scale(new Vec3(...$this->rest['scale']));
        return $matrix;
    }
}
