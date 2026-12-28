<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GameEngine\Scene\Camera;
use GameEngine\Scene\CameraEffect;
use GameEngine\Scene\Scene;
use GL\Math\Mat4;
use GL\Math\Vec3;
use GL\Math\Vec4;

/** @internal Converts between world space and logical window coordinates. */
final class ViewportProjection
{
    private ?Mat4 $inverse = null;

    private function __construct(
        public readonly Mat4 $matrix,
        public readonly Vec3 $eye,
        public readonly ViewportBounds $bounds,
        public readonly ViewportKind $kind,
        public readonly bool $showGrid,
        public readonly CameraEffect $cameraEffect = CameraEffect::Normal,
    ) {
    }

    public static function perspective(Scene $scene, ViewportBounds $bounds, ?Camera $camera = null, bool $showGrid = true): self
    {
        $aspect = $bounds->aspect();
        return new self(
            $camera?->viewProjection($aspect) ?? $scene->viewProjection($aspect),
            $camera?->worldPosition() ?? $scene->cameraPosition,
            $bounds,
            ViewportKind::Perspective,
            $showGrid,
            $camera?->viewEffect ?? CameraEffect::Normal,
        );
    }

    public static function orthographic(ViewportKind $kind, ViewportBounds $bounds, Vec3 $center, float $halfSize): self
    {
        $axis = $kind->gridNormalAxis();
        $eye = $center + new Vec3($axis === 0 ? 60.0 : 0.0, $axis === 1 ? 60.0 : 0.0, $axis === 2 ? 60.0 : 0.0);
        $view = new Mat4();
        $view->lookAt($eye, $center, $axis === 1 ? new Vec3(0, 0, -1) : new Vec3(0, 1, 0));
        $aspect = $bounds->aspect();
        $halfWidth = $halfSize * max(1.0, $aspect);
        $halfHeight = $halfSize / min(1.0, $aspect);
        $projection = new Mat4();
        $projection->ortho(-$halfWidth, $halfWidth, -$halfHeight, $halfHeight, 0.1, 120.0);

        return new self($projection * $view, $eye, $bounds, $kind, true);
    }

    public function withBounds(ViewportBounds $bounds): self
    {
        return new self($this->matrix, $this->eye, $bounds, $this->kind, $this->showGrid, $this->cameraEffect);
    }

    /** @return array{float, float}|null */
    public function project(Vec3 $point): ?array
    {
        // PHP-GLFW's overloaded multiplication needs a local matrix operand here.
        $matrix = $this->matrix;
        $clip = $matrix * new Vec4($point->x, $point->y, $point->z, 1.0);
        if ($clip->w <= 0.0 || abs($clip->z) > $clip->w) {
            return null;
        }

        return [
            $this->bounds->left + (1.0 + $clip->x / $clip->w) * $this->bounds->width / 2.0,
            $this->bounds->top + (1.0 - $clip->y / $clip->w) * $this->bounds->height / 2.0,
        ];
    }

    /** @return array{Vec3, Vec3} Ray origin on the near plane and direction spanning to the far plane. */
    public function ray(float $x, float $y): array
    {
        $inverse = $this->inverse ??= Mat4::inverted($this->matrix);
        $ndcX = 2.0 * ($x - $this->bounds->left) / $this->bounds->width - 1.0;
        $ndcY = 1.0 - 2.0 * ($y - $this->bounds->top) / $this->bounds->height;
        $near = $inverse * new Vec4($ndcX, $ndcY, -1.0, 1.0);
        $far = $inverse * new Vec4($ndcX, $ndcY, 1.0, 1.0);
        $origin = new Vec3($near->x / $near->w, $near->y / $near->w, $near->z / $near->w);
        $end = new Vec3($far->x / $far->w, $far->y / $far->w, $far->z / $far->w);

        return [$origin, $end - $origin];
    }
}
