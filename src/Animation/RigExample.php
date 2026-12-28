<?php

declare(strict_types=1);

namespace GameEngine\Animation;

use GameEngine\Scene\Bone3D;
use GameEngine\Scene\Entity;
use GameEngine\Scene\Mesh;
use GameEngine\Scene\Skeleton3D;
use GameEngine\Scene\Skin3D;
use GameEngine\Scene\SkinnedMesh3D;
use GL\Math\Vec3;

/** @internal A small editable rig with sample animations and a blend state. */
final class RigExample
{
    /** @return array{Skeleton3D, list<array{Entity, ?Entity}>} */
    public static function create(string $name): array
    {
        $rig = new Skeleton3D($name);
        $base = new Bone3D('Base Bone');
        $tip = new Bone3D('Tip Bone', ['position' => [0, 1.45, 0], 'rotation' => [0, 0, 0], 'scale' => [1, 1, 1]]);
        $mesh = new SkinnedMesh3D(self::skin(), '..', 'Skinned Arm');
        $player = new AnimationPlayer();
        $player->configure([
            'autoplay' => 'Slow Wave',
            'clips' => [
                'Idle' => self::clip(1.0, 0.0),
                'Slow Wave' => self::clip(2.8, 0.60),
                'Fast Wave' => self::clip(1.5, 1.05),
            ],
        ]);
        $tree = new AnimationTree();
        $tree->configure([
            'player' => $player->name, 'initial' => 'Wave',
            'states' => ['Idle' => 'Idle', 'Wave' => [[0.0, 'Slow Wave'], [1.0, 'Fast Wave']]],
            'transitions' => [
                ['from' => 'Wave', 'to' => 'Idle', 'duration' => 0.35, 'event' => 'rest'],
                ['from' => 'Idle', 'to' => 'Wave', 'duration' => 0.35, 'event' => 'wave'],
            ],
            'blendPosition' => 0.35,
        ]);
        $rig->position = new Vec3(2.3, 0, 0);
        return [$rig, [[$rig, null], [$base, $rig], [$tip, $base], [$mesh, $rig], [$player, $rig], [$tree, $rig]]];
    }

    private static function clip(float $duration, float $angle): array
    {
        return ['duration' => $duration, 'loop' => true, 'tracks' => [
            ['node' => 'Base Bone', 'property' => 'rotation', 'keys' => [
                [0.0, [0, 0, 0]], [$duration / 2, [0, $angle * 0.32, 0]], [$duration, [0, 0, 0]],
            ]],
            ['node' => 'Base Bone/Tip Bone', 'property' => 'rotation', 'keys' => [
                [0.0, [0, 0, 0]], [$duration / 4, [0, 0, $angle]], [$duration / 2, [0, 0, 0]],
                [$duration * 0.75, [0, 0, -$angle]], [$duration, [0, 0, 0]],
            ]],
        ]];
    }

    private static function skin(): Skin3D
    {
        $vertices = [];
        $weights = [];
        for ($segment = 0; $segment < 8; ++$segment) {
            $shade = 0.7 + ($segment % 2) * 0.16;
            $cube = Mesh::cube($segment < 4 ? [0.22, $shade, 0.94] : [0.94, $shade * 0.59, 0.24]);
            foreach (array_chunk($cube->vertices, Mesh::COMPONENTS_PER_VERTEX) as [$x, $y, $z, $r, $g, $b]) {
                $height = ($segment + 0.5) * 0.365 + $y * 0.175;
                $tip = max(0.0, min(1.0, ($height - 1.05) / 0.85));
                array_push($vertices, $x * 0.37, $height, $z * 0.31, $r, $g, $b);
                $weights[] = [[0, 1.0 - $tip], [1, $tip]];
            }
        }
        return new Skin3D(new Mesh($vertices), ['Base Bone', 'Base Bone/Tip Bone'], $weights);
    }
}
