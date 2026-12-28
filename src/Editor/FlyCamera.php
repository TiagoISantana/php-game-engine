<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use GameEngine\Input;
use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\Entity;
use GameEngine\Scene\Scene;
use GL\Math\Vec3;

/** @internal First-person camera controls for the editor viewport. */
final class FlyCamera
{
    private const SPEED = 6.0;
    private const ZOOM_STEP = 1.2;
    private const LOOK_SENSITIVITY = 0.003;

    public function move(Scene $scene, Input $input, float $deltaTime, float $scrollY, bool $keyboard = true): bool
    {
        $forwardInput = $keyboard ? (int) $input->isDown(GLFW_KEY_W) - (int) $input->isDown(GLFW_KEY_S) : 0;
        $strafeInput = $keyboard ? (int) $input->isDown(GLFW_KEY_D) - (int) $input->isDown(GLFW_KEY_A) : 0;
        if ($forwardInput === 0 && $strafeInput === 0 && $scrollY === 0.0) {
            return false;
        }

        $position = $scene->cameraPosition;
        $target = $scene->cameraTarget;
        $direction = $target - $position;
        $forward = Vec3::normalized($direction);
        $right = Vec3::normalized(Vec3::cross($forward, new Vec3(0, 1, 0)));
        $step = self::SPEED * $deltaTime / max(1.0, hypot($forwardInput, $strafeInput));
        $movement = $forward * ($forwardInput * $step + $scrollY * self::ZOOM_STEP)
            + $right * ($strafeInput * $step);

        $scene->cameraPosition = $position + $movement;
        $scene->cameraTarget = $target + $movement;
        return true;
    }

    public function look(Scene $scene, float $mouseX, float $mouseY): void
    {
        $position = $scene->cameraPosition;
        $target = $scene->cameraTarget;
        $direction = $target - $position;
        $yaw = atan2($direction->x, -$direction->z) + $mouseX * self::LOOK_SENSITIVITY;
        $pitch = atan2($direction->y, hypot($direction->x, $direction->z)) - $mouseY * self::LOOK_SENSITIVITY;
        $pitchLimit = deg2rad(89.0);
        $pitch = max(-$pitchLimit, min($pitchLimit, $pitch));
        $forward = new Vec3(sin($yaw) * cos($pitch), sin($pitch), -cos($yaw) * cos($pitch));

        $scene->cameraTarget = $position + $forward * $direction->length();
    }

    public function frame(Scene $scene, Entity ...$roots): void
    {
        if ($roots === []) {
            return;
        }
        $minimum = [INF, INF, INF];
        $maximum = [-INF, -INF, -INF];
        foreach ($roots as $root) {
            foreach ($scene->subtree($root) as $node) {
                if ($node->mesh === null) {
                    continue;
                }
                $bounds = Bounds3D::forNode($node);
                foreach (Bounds3D::AXES as $index => $axis) {
                    $minimum[$index] = min($minimum[$index], $bounds->minimum->{$axis});
                    $maximum[$index] = max($maximum[$index], $bounds->maximum->{$axis});
                }
            }
        }
        $target = $roots[0]->worldPosition();
        $distance = 5.0;
        if (is_finite($minimum[0]) && is_finite($maximum[0])) {
            $lower = new Vec3(...$minimum);
            $upper = new Vec3(...$maximum);
            $target = ($lower + $upper) * 0.5;
            $distance = max(4.5, Vec3::distance($lower, $upper) * 1.8);
        }
        $offset = $scene->cameraPosition - $scene->cameraTarget;
        $direction = $offset->length() > 0.001 ? Vec3::normalized($offset) : new Vec3(0, 0, 1);
        $scene->cameraPosition = $target + $direction * $distance;
        $scene->cameraTarget = $target;
    }
}
