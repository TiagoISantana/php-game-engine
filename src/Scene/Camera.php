<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use GL\Math\Mat4;
use GL\Math\Vec3;
use GL\Math\Vec4;
use InvalidArgumentException;

final class Camera extends Entity
{
    public CameraEffect $viewEffect = CameraEffect::Normal;

    public function __construct(
        string $name = 'Camera',
        public readonly float $fieldOfView = 45.0,
    ) {
        if (!is_finite($fieldOfView) || $fieldOfView <= 0.0 || $fieldOfView >= 180.0) {
            throw new InvalidArgumentException('Camera field of view must be between 0 and 180 degrees.');
        }
        parent::__construct(null, $name);
    }

    public function forwardDirection(): Vec3
    {
        $rotation = $this->worldRotationMatrix();
        $forward = $rotation * new Vec4(0, 0, -1, 0);

        return new Vec3($forward->x, $forward->y, $forward->z);
    }

    public function aimAt(Vec3 $target): void
    {
        $position = $this->worldPosition();
        $direction = $target - $position;
        if ($direction->length() < 0.00001) {
            return;
        }
        $up = abs(Vec3::normalized($direction)->y) >= 0.9999 ? new Vec3(0, 0, 1) : new Vec3(0, 1, 0);
        $view = new Mat4();
        $view->lookAt($position, $target, $up);
        $this->setWorldRotationMatrix(Mat4::inverted($view));
    }

    public function viewProjection(float $aspect): Mat4
    {
        $projection = new Mat4();
        $projection->perspective(deg2rad($this->fieldOfView), $aspect, 0.1, 100.0);

        return $projection * Mat4::inverted($this->poseMatrix());
    }

    /** @internal @return list<Vec3> World-space corners of the camera's frame at this distance. */
    public function frustumCorners(float $aspect, float $distance): array
    {
        $halfHeight = $distance * tan(deg2rad($this->fieldOfView) / 2.0);
        $halfWidth = $halfHeight * $aspect;
        $pose = $this->poseMatrix();
        $corners = [];
        foreach ([[-1, -1], [1, -1], [1, 1], [-1, 1]] as [$x, $y]) {
            $world = $pose * new Vec4($x * $halfWidth, $y * $halfHeight, -$distance, 1.0);
            $corners[] = new Vec3($world->x, $world->y, $world->z);
        }

        return $corners;
    }

    private function poseMatrix(): Mat4
    {
        $pose = new Mat4();
        $pose->translate($this->worldPosition());

        return $pose * $this->worldRotationMatrix();
    }
}
