<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\Entity;

/** @internal Packs box blockers and the lights that can reach them. */
final class LocalLightOcclusion
{
    public const GROUP = 'local_light_blocker';
    public const MAX_BLOCKERS = 24;

    /**
     * @param list<Entity> $nodes Meshes whose local bounding boxes block light.
     * @return array{int, list<float>, list<float>} Box count, inverse box rows, and light masks.
     */
    public static function build(array $nodes, array $positions, array $colors): array
    {
        $rows = $masks = [];
        foreach ($nodes as $node) {
            $mesh = $node->mesh;
            if ($mesh === null) {
                continue;
            }
            [$minX, $minY, $minZ] = $mesh->minimum;
            [$maxX, $maxY, $maxZ] = $mesh->maximum;
            if ($maxX <= $minX || $maxY <= $minY || $maxZ <= $minZ) {
                continue;
            }
            $bounds = Bounds3D::forNode($node);
            $min = $bounds->minimum;
            $max = $bounds->maximum;
            $mask = 0;
            for ($i = 0, $count = count($positions); $i < $count; $i += 4) {
                if ((int) $colors[$i + 3] % 4 === 0) {
                    continue;
                }
                [$x, $y, $z, $range] = array_slice($positions, $i, 4);
                $dx = max($min->x - $x, 0.0, $x - $max->x);
                $dy = max($min->y - $y, 0.0, $y - $max->y);
                $dz = max($min->z - $z, 0.0, $z - $max->z);
                if ($dx * $dx + $dy * $dy + $dz * $dz < $range * $range) {
                    $mask |= 1 << intdiv($i, 4);
                }
            }
            if ($mask === 0 || ($inverse = $node->inverseModelMatrix()) === null) {
                continue;
            }
            // Express the segment in the box's local space so rotated walls keep their actual shape.
            foreach ([[$minX, $maxX], [$minY, $maxY], [$minZ, $maxZ]] as $axis => [$low, $high]) {
                $scale = 2.0 / ($high - $low);
                array_push($rows, $inverse[$axis] * $scale, $inverse[4 + $axis] * $scale, $inverse[8 + $axis] * $scale,
                    ($inverse[12 + $axis] - ($high + $low) * 0.5) * $scale);
            }
            $masks[] = (float) $mask;
            if (count($masks) === self::MAX_BLOCKERS) {
                break;
            }
        }
        return [count($masks), $rows, $masks];
    }
}
