<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Scene\Entity;
use GameEngine\Scene\Node3D;
use GameEngine\Scene\Scene;
use GL\Math\Quat;
use RuntimeException;

/** @internal Converts glTF transform channels to editable engine keyframes. */
final class GltfAnimationImporter
{
    private const PROPERTIES = ['translation' => 'position', 'rotation' => 'rotation', 'scale' => 'scale'];
    private const BAKE_RATE = 30;

    /**
     * @param list<array> $animations
     * @param array<int, Entity> $targets
     * @param Closure(mixed, string): list<list<float>> $readSamples
     * @return array<string, array{duration: float, loop: bool, tracks: array}>
     */
    public static function clips(array $animations, array $targets, Scene $scene, Entity $root, Closure $readSamples): array
    {
        $clips = $rest = [];
        $rotation = new Node3D();
        $paths = [];
        foreach ($animations as $index => $animation) {
            $tracks = [];
            $duration = 0.0;
            foreach ($animation['channels'] ?? [] as $channel) {
                $target = $channel['target']['node'] ?? null;
                $property = self::PROPERTIES[$channel['target']['path'] ?? ''] ?? null;
                if (!is_int($target) || !isset($targets[$target]) || $property === null) {
                    continue;
                }
                $path = $paths[$target] ??= $scene->pathTo($targets[$target], $root)
                    ?? throw new RuntimeException('Could not resolve an imported animation target.');
                $sampler = $animation['samplers'][$channel['sampler'] ?? -1] ?? null;
                if (!is_array($sampler)) {
                    throw new RuntimeException('Invalid glTF animation sampler.');
                }
                $keys = self::keys($sampler, $readSamples, $property === 'rotation' ? $rotation : null);
                $duration = max($duration, $keys[array_key_last($keys)][0]);
                $track = ['node' => $path, 'property' => $property, 'keys' => $keys];
                if (($sampler['interpolation'] ?? null) === 'STEP') {
                    $track['interpolation'] = 'step';
                }
                $key = $path . "\0" . $property;
                $tracks[$key] = $track;
                $value = $targets[$target]->{$property};
                $rest[$key] ??= ['node' => $path, 'property' => $property, 'keys' => [[0.0, [$value->x, $value->y, $value->z]]]];
            }
            if ($tracks === []) {
                continue;
            }
            $label = $animation['name'] ?? '';
            $label = is_string($label) ? trim(str_replace("\0", '', $label)) : '';
            $base = $label === '' ? 'Animation ' . ($index + 1) : $label;
            if ((string) (int) $base === $base) {
                $base = 'Animation ' . $base;
            }
            $name = $base;
            for ($suffix = 2; isset($clips[$name]); ++$suffix) {
                $name = $base . ' ' . $suffix;
            }
            $clips[$name] = ['duration' => $duration > 0.0 ? $duration : 1.0 / self::BAKE_RATE, 'loop' => false, 'tracks' => $tracks];
        }
        foreach ($clips as &$clip) {
            // Return properties that other clips animate to their authored pose when switching clips.
            $clip['tracks'] = array_values($clip['tracks'] + $rest);
        }
        unset($clip);
        return $clips;
    }

    private static function keys(array $sampler, Closure $readSamples, ?Entity $rotation): array
    {
        $times = array_column($readSamples($sampler['input'] ?? null, 'SCALAR'), 0);
        $values = $readSamples($sampler['output'] ?? null, $rotation === null ? 'VEC3' : 'VEC4');
        $mode = $sampler['interpolation'] ?? 'LINEAR';
        $cubic = $mode === 'CUBICSPLINE';
        if (!in_array($mode, ['LINEAR', 'STEP', 'CUBICSPLINE'], true) || count($values) !== count($times) * ($cubic ? 3 : 1)) {
            throw new RuntimeException('Invalid glTF animation samples or interpolation.');
        }
        $keys = [];
        foreach ($times as $index => $time) {
            if ($time < 0 || ($index > 0 && $time <= $times[$index - 1])) {
                throw new RuntimeException('glTF key times must increase from zero or later.');
            }
            if ($cubic && $index > 0) {
                $start = $times[$index - 1];
                $span = $time - $start;
                $a = 3 * ($index - 1);
                $b = 3 * $index;
                $steps = (int) min(60, ceil($span * self::BAKE_RATE));
                for ($step = 1; $step < $steps; ++$step) {
                    $t = $step / $steps;
                    $sample = self::cubic($values[$a + 1], $values[$a + 2], $values[$b + 1], $values[$b], $t, $span);
                    $keys[] = [$start + $span * $t, self::value($sample, $rotation)];
                }
            }
            $keys[] = [$time, self::value($values[$cubic ? 3 * $index + 1 : $index], $rotation)];
        }
        return $keys;
    }

    private static function cubic(array $from, array $out, array $to, array $in, float $t, float $span): array
    {
        $square = $t * $t;
        $cube = $square * $t;
        return array_map(static fn (float $a, float $out, float $b, float $in): float =>
            (2 * $cube - 3 * $square + 1) * $a + ($cube - 2 * $square + $t) * $span * $out
            + (-2 * $cube + 3 * $square) * $b + ($cube - $square) * $span * $in, $from, $out, $to, $in);
    }

    private static function value(array $value, ?Entity $rotation): array
    {
        if ($rotation === null) {
            return $value;
        }
        [$x, $y, $z, $w] = $value;
        $quat = new Quat($w, $x, $y, $z);
        if ($quat->length() === 0.0) {
            throw new RuntimeException('A glTF rotation key needs a nonzero quaternion.');
        }
        $rotation->setRotationMatrix(Quat::normalized($quat)->mat4());
        return [$rotation->rotation->x, $rotation->rotation->y, $rotation->rotation->z];
    }
}
