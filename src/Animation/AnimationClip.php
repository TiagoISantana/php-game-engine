<?php

declare(strict_types=1);

namespace GameEngine\Animation;

use GameEngine\Scene\Entity;
use GameEngine\Scene\Scene;
use GL\Math\Mat4;
use GL\Math\Quat;
use GL\Math\Vec3;
use InvalidArgumentException;

/** An immutable set of transform keyframes. Rotation keys use XYZ radians. */
final class AnimationClip
{
    /** @param list<array{node: string, property: string, keys: list<array{float, array{float, float, float}}>, interpolation?: string}> $tracks */
    public function __construct(public readonly float $duration, public readonly bool $loop, public readonly array $tracks)
    {
        if (!is_finite($duration) || $duration <= 0.0 || !array_is_list($tracks)) {
            throw new InvalidArgumentException('A clip needs a positive duration and a list of tracks.');
        }
        foreach ($tracks as $track) {
            if (!is_array($track) || !is_string($track['node'] ?? null) || $track['node'] === ''
                || !in_array($track['property'] ?? null, ['position', 'rotation', 'scale'], true)
                || !in_array($track['interpolation'] ?? 'linear', ['linear', 'step'], true)
                || !is_array($track['keys'] ?? null) || !array_is_list($track['keys']) || $track['keys'] === []) {
                throw new InvalidArgumentException('A track needs a node path, a transform property, and keyframes.');
            }
            $previous = -INF;
            foreach ($track['keys'] as $key) {
                if (!is_array($key) || !array_is_list($key) || count($key) !== 2 || !self::number($key[0])
                    || $key[0] < 0.0 || $key[0] > $duration || $key[0] <= $previous || !self::vector($key[1])) {
                    throw new InvalidArgumentException('Use increasing key times within the clip and three numeric values per key.');
                }
                $previous = $key[0];
            }
        }
    }

    public static function fromRecord(array $record): self
    {
        if (!self::number($record['duration'] ?? null) || !is_bool($record['loop'] ?? null) || !is_array($record['tracks'] ?? null)) {
            throw new InvalidArgumentException('A clip needs duration, loop, and tracks.');
        }
        return new self($record['duration'], $record['loop'], $record['tracks']);
    }

    /** @return array<string, array{string, string, Vec3|Quat}> */
    public function sample(float $time, bool $wrap = true): array
    {
        $time = $this->loop && $wrap ? fmod(max(0.0, $time), $this->duration) : max(0.0, min($this->duration, $time));
        $pose = [];
        foreach ($this->tracks as $track) {
            ['node' => $path, 'property' => $property, 'keys' => $keys] = $track;
            $low = 0;
            $high = count($keys) - 1;
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                if ($keys[$middle][0] < $time) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                }
            }
            $last = $keys[$low];
            $first = $low > 0 && $time < $last[0] ? $keys[$low - 1] : $last;
            $weight = $last[0] > $first[0] ? ($time - $first[0]) / ($last[0] - $first[0]) : 0.0;
            if (($track['interpolation'] ?? 'linear') === 'step' && $time < $last[0]) {
                $weight = 0.0;
            }
            $a = new Vec3(...$first[1]);
            $b = new Vec3(...$last[1]);
            $value = $property === 'rotation'
                ? Quat::slerp(self::rotation($a), self::rotation($b), $weight)
                : $a * (1.0 - $weight) + $b * $weight;
            $pose[$path . "\0" . $property] = [$path, $property, $value];
        }
        return $pose;
    }

    public static function apply(Scene $scene, ?Entity $root, array $pose): void
    {
        foreach ($pose as [$path, $property, $value]) {
            $node = $scene->findNode($path, $root);
            if ($node === null) {
                continue;
            }
            if ($value instanceof Quat) {
                $node->setRotationMatrix($value->mat4());
            } else {
                $node->{$property} = $value->copy();
            }
        }
    }

    public static function blend(array $a, array $b, float $weight, array $rest = []): array
    {
        $pose = [];
        foreach ($a + $b as $key => [$path, $property, $fallback]) {
            $from = $a[$key][2] ?? $rest[$key][2] ?? $fallback;
            $to = $b[$key][2] ?? $rest[$key][2] ?? $fallback;
            $value = $from instanceof Quat && $to instanceof Quat
                ? Quat::slerp($from, $to, $weight)
                : $from * (1.0 - $weight) + $to * $weight;
            $pose[$key] = [$path, $property, $value];
        }
        return $pose;
    }

    public static function rotation(Vec3 $euler): Quat
    {
        $matrix = new Mat4();
        $matrix->rotate($euler->x, new Vec3(1, 0, 0));
        $matrix->rotate($euler->y, new Vec3(0, 1, 0));
        $matrix->rotate($euler->z, new Vec3(0, 0, 1));
        return Quat::fromMat4($matrix);
    }

    public static function vector(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && count($value) === 3
            && self::number($value[0]) && self::number($value[1]) && self::number($value[2]);
    }

    private static function number(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite($value);
    }
}
