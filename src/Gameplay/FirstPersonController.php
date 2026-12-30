<?php

declare(strict_types=1);

namespace GameEngine\Gameplay;

use GameEngine\Input;
use GameEngine\Physics\PhysicsQueries;
use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\Camera;
use GameEngine\Scene\PhysicsBody3D;
use GameEngine\Scene\Scene;
use GL\Math\Vec3;

/** Moves and aims the game camera with mapped controls and captured mouse input. */
final class FirstPersonController
{
    private const SPEED = 3.0;
    private const LOOK_SENSITIVITY = 0.003;
    private const LOOK_SPEED = 2.5;
    private const BODY_RADIUS = 0.24;
    private const EYE_HEIGHT = 1.55;
    private const SEPARATION = 0.0001;
    private const JUMP_SPEED = 5.6;
    private const GROUND_CHECK_DISTANCE = 0.02;
    private bool $started = false;
    private float $verticalVelocity = 0.0;
    private ?Scene $motionScene = null;
    private ?Camera $motionCamera = null;

    public function __construct(
        private readonly bool $jumpEnabled = false,
        private readonly bool $moveParentBody = false,
        private readonly float $speed = self::SPEED,
        private readonly bool $sceneOwned = false,
    ) {
    }

    public function update(Scene $scene, Input $input, float $deltaTime, float $mouseSensitivity = 1.0): void
    {
        if (!$this->sceneOwned && $scene->firstPerson !== null) {
            return;
        }
        if (!$input->isFocused() || $input->isGameplayInputBlocked()) {
            return;
        }
        $this->updateMouseCapture($input);
        [$mouseX, $mouseY] = $input->mouseDelta();
        $yawDelta = $mouseX * self::LOOK_SENSITIVITY * $mouseSensitivity + self::LOOK_SPEED * $deltaTime
            * ($input->getActionStrength('look_right') - $input->getActionStrength('look_left'));
        $pitchDelta = -$mouseY * self::LOOK_SENSITIVITY * $mouseSensitivity + self::LOOK_SPEED * $deltaTime
            * ($input->getActionStrength('look_up') - $input->getActionStrength('look_down'));
        $looking = $yawDelta !== 0.0 || $pitchDelta !== 0.0;
        $forwardInput = $input->getActionStrength('move_forward') - $input->getActionStrength('move_backward');
        $strafeInput = $input->getActionStrength('move_right') - $input->getActionStrength('move_left');
        $moving = $forwardInput !== 0.0 || $strafeInput !== 0.0;
        if (!$looking && !$moving && !$this->jumpEnabled) {
            return;
        }

        $camera = $scene->activeCamera();
        $parent = $camera?->parent();
        $body = $this->moveParentBody && $parent instanceof PhysicsBody3D ? $parent : null;
        $position = $camera?->worldPosition() ?? $scene->cameraPosition;
        $direction = $camera?->forwardDirection() ?? ($scene->cameraTarget - $position);
        $horizontal = hypot($direction->x, $direction->z);
        $yaw = ($horizontal < 0.00001 ? 0.0 : atan2($direction->x, -$direction->z)) + $yawDelta;
        $pitch = atan2($direction->y, $horizontal) + $pitchDelta;
        $pitchLimit = deg2rad(89.0);
        $pitch = max(-$pitchLimit, min($pitchLimit, $pitch));

        $forward = new Vec3(sin($yaw), 0, -cos($yaw));
        $right = new Vec3(cos($yaw), 0, sin($yaw));
        $step = $this->speed * $deltaTime / max(1.0, hypot($forwardInput, $strafeInput));
        $movement = $forward * ($forwardInput * $step) + $right * ($strafeInput * $step);
        if ($moving || $this->jumpEnabled) {
            $jumpRequested = $this->jumpEnabled && $input->isActionJustPressed('jump');
            $movement = $this->move($scene, $camera, $body, $position, $movement, $jumpRequested, $deltaTime);
        }
        $position = $position + $movement;
        $aim = new Vec3($forward->x * cos($pitch), sin($pitch), $forward->z * cos($pitch));

        if ($camera !== null) {
            if ($moving || $movement->y !== 0.0) {
                if ($body !== null) {
                    $body->setWorldPosition($body->worldPosition() + $movement);
                } else {
                    $camera->setWorldPosition($position);
                }
            }
            if ($looking) {
                $camera->aimAt($camera->worldPosition() + $aim);
            }
        } else {
            $scene->cameraPosition = $position;
            $scene->cameraTarget = $looking ? $position + $aim * max(1.0, $direction->length()) : $scene->cameraTarget + $movement;
        }
    }

    private function move(Scene $scene, ?Camera $camera, ?PhysicsBody3D $body, Vec3 $eye, Vec3 $movement, bool $jumpRequested, float $deltaTime): Vec3
    {
        $radius = self::BODY_RADIUS;
        $box = $body?->collisionBounds()
            ?? new Bounds3D($eye + new Vec3(-$radius, -self::EYE_HEIGHT, -$radius), $eye + new Vec3($radius, 0.12, $radius));
        if (!$box->hasVolume()) {
            return $movement;
        }
        $queries = $scene->physicsQueries();
        $exclude = [];
        for ($node = $camera?->parent(); $node !== null; $node = $node->parent()) {
            if ($node instanceof PhysicsBody3D) {
                $exclude[] = $node;
            }
        }
        if (!$this->jumpEnabled || $deltaTime <= 0.0) {
            return self::slide($queries, $box, $movement, $exclude);
        }

        if ($scene !== $this->motionScene || $camera !== $this->motionCamera) {
            $this->motionScene = $scene;
            $this->motionCamera = $camera;
            $this->verticalVelocity = 0.0;
        }
        if ($jumpRequested && $this->verticalVelocity <= 0.0) {
            $ground = $queries->castBox($box, new Vec3(0, -self::GROUND_CHECK_DISTANCE, 0), exclude: $exclude, blockingOnly: true);
            if (($ground?->normal->y ?? 0.0) > 0.5) {
                $this->verticalVelocity = self::JUMP_SPEED;
            }
        }

        $gravity = $scene->gravity->y;
        $height = ($this->verticalVelocity + 0.5 * $gravity * $deltaTime) * $deltaTime;
        $this->verticalVelocity += $gravity * $deltaTime;
        $vertical = new Vec3(0, $height, 0);
        if ($height !== 0.0) {
            $hit = $queries->castBox($box, $vertical, exclude: $exclude, blockingOnly: true);
            if ($hit !== null) {
                $distance = max(0.0, abs($height) * $hit->fraction - self::SEPARATION);
                $vertical->y = $height < 0.0 ? -$distance : $distance;
                $this->verticalVelocity = 0.0;
            }
        }
        return $vertical + self::slide($queries, $box->translated($vertical), $movement, $exclude);
    }

    /** @param list<PhysicsBody3D> $exclude */
    private static function slide(PhysicsQueries $queries, Bounds3D $box, Vec3 $movement, array $exclude): Vec3
    {
        $moved = new Vec3(0, 0, 0);
        for ($contact = 0; $contact < 3 && ($distance = $movement->length()) > 0.0; ++$contact) {
            $hit = $queries->castBox($box, $movement, exclude: $exclude, blockingOnly: true);
            if ($hit === null) {
                return $moved + $movement;
            }
            $safe = max(0.0, $hit->fraction - self::SEPARATION / $distance);
            $step = $movement * $safe;
            $moved = $moved + $step;
            $box = $box->translated($step);
            $horizontal = new Vec3($hit->normal->x, 0, $hit->normal->z);
            if ($horizontal->length() === 0.0) {
                break;
            }
            $normal = Vec3::normalized($horizontal);
            $remaining = $movement * (1.0 - $safe);
            $movement = $remaining - $normal * min(0.0, Vec3::dot($remaining, $normal));
        }
        return $moved;
    }

    private function updateMouseCapture(Input $input): void
    {
        if (!$this->started) {
            if (!$input->isUiPointerCaptured()) {
                $this->started = true;
                $input->setMouseCaptured(true);
            }
        } elseif ($input->isActionJustPressed('toggle_mouse_capture')) {
            $input->setMouseCaptured(!$input->isMouseCaptured());
        } elseif (!$input->isMouseCaptured() && !$input->isUiPointerCaptured()
            && $input->mousePresses(GLFW_MOUSE_BUTTON_LEFT) !== []) {
            $input->setMouseCaptured(true);
        }
    }
}
