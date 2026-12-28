<?php

declare(strict_types=1);

namespace GameEngine\Animation;

use GameEngine\Scene\Scene;
use GameEngine\Scene\Skeleton3D;

/** @internal Samples clips and trees before running procedural pose modifiers. */
final class AnimationSystem
{
    public static function advance(Scene $scene, float $deltaTime): void
    {
        $players = $trees = $skeletons = [];
        foreach ($scene->entities() as $node) {
            if ($node instanceof AnimationPlayer) {
                $players[] = $node;
            } elseif ($node instanceof AnimationTree) {
                $trees[] = $node;
            } elseif ($node instanceof Skeleton3D) {
                $skeletons[] = $node;
            }
        }
        $driven = [];
        foreach ($trees as $tree) {
            $player = $scene->contains($tree) ? $tree->player($scene) : null;
            if ($player !== null && !isset($driven[spl_object_id($player)])) {
                $driven[spl_object_id($player)] = true;
                $tree->advance($scene, $player, $deltaTime);
            }
        }
        foreach ($players as $player) {
            if (!isset($driven[spl_object_id($player)]) && $scene->contains($player)) {
                $player->advance($scene, $deltaTime);
            }
        }
        foreach ($skeletons as $skeleton) {
            if ($scene->contains($skeleton)) {
                $skeleton->modify($scene, $deltaTime);
            }
        }
    }
}
