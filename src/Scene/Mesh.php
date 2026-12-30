<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use GL\Math\Vec4;
use InvalidArgumentException;

final class Mesh
{
    public const COMPONENTS_PER_VERTEX = 6;
    public const CUBE_CORNERS = [
        [-1, -1, -1],
        [ 1, -1, -1],
        [ 1,  1, -1],
        [-1,  1, -1],
        [-1, -1,  1],
        [ 1, -1,  1],
        [ 1,  1,  1],
        [-1,  1,  1],
    ];

    /** @var list<float> */
    public readonly array $vertices;
    /** @var list<float>|null */
    public readonly ?array $texcoords;
    /** @var array{float, float, float} */
    public readonly array $minimum;
    /** @var array{float, float, float} */
    public readonly array $maximum;

    /**
     * @param list<float|int> $vertices Triangle vertices in x, y, z, r, g, b order.
     * @param list<float|int>|null $texcoords One UV pair per vertex, with V increasing up the image.
     */
    public function __construct(array $vertices, ?array $texcoords = null)
    {
        if ($vertices === [] || !array_is_list($vertices) || count($vertices) % (3 * self::COMPONENTS_PER_VERTEX) !== 0) {
            throw new InvalidArgumentException('A mesh needs complete triangles with three position and three color components per vertex.');
        }
        if ($texcoords !== null) {
            if (!array_is_list($texcoords) || count($texcoords) !== 2 * intdiv(count($vertices), self::COMPONENTS_PER_VERTEX)) {
                throw new InvalidArgumentException('A textured mesh needs two UV components per vertex.');
            }
            foreach ($texcoords as $index => $value) {
                if ((!is_int($value) && !is_float($value)) || !is_finite($value)) {
                    throw new InvalidArgumentException('Mesh UV components must be finite numbers.');
                }
                if (is_int($value)) {
                    $texcoords[$index] = (float) $value;
                }
            }
        }

        $minimum = [INF, INF, INF];
        $maximum = [-INF, -INF, -INF];
        foreach ($vertices as $index => $value) {
            if ((!is_int($value) && !is_float($value)) || !is_finite($value)) {
                throw new InvalidArgumentException('Mesh components must be finite numbers.');
            }
            if (is_int($value)) {
                $vertices[$index] = (float) $value;
            }
            $axis = $index % self::COMPONENTS_PER_VERTEX;
            if ($axis < 3) {
                $minimum[$axis] = min($minimum[$axis], (float) $value);
                $maximum[$axis] = max($maximum[$axis], (float) $value);
            }
        }
        $this->vertices = $vertices;
        $this->texcoords = $texcoords;
        $this->minimum = $minimum;
        $this->maximum = $maximum;
    }

    /** @return iterable<Vec4> Homogeneous corners of the mesh's local bounds. */
    public function boundsCorners(): iterable
    {
        foreach (self::CUBE_CORNERS as [$x, $y, $z]) {
            yield new Vec4(
                $x < 0 ? $this->minimum[0] : $this->maximum[0],
                $y < 0 ? $this->minimum[1] : $this->maximum[1],
                $z < 0 ? $this->minimum[2] : $this->maximum[2],
                1.0,
            );
        }
    }

    /** Creates a plane on the XZ axes with an optional checkerboard pattern. */
    public static function plane(int $tiles = 1): self
    {
        if ($tiles < 1) {
            throw new InvalidArgumentException('A plane needs at least one tile per side.');
        }

        $colors = [[0.18, 0.23, 0.30], [0.23, 0.285, 0.36]];
        $tileSize = 2.0 / $tiles;
        $vertices = [];
        for ($row = 0; $row < $tiles; ++$row) {
            $back = -1.0 + $row * $tileSize;
            $front = -1.0 + ($row + 1) * $tileSize;

            for ($column = 0; $column < $tiles; ++$column) {
                $left = -1.0 + $column * $tileSize;
                $right = -1.0 + ($column + 1) * $tileSize;
                $color = $colors[($row + $column) % 2];

                $frontLeft = [$left, 0.0, $front, ...$color];
                $frontRight = [$right, 0.0, $front, ...$color];
                $backRight = [$right, 0.0, $back, ...$color];
                $backLeft = [$left, 0.0, $back, ...$color];
                array_push($vertices, ...$frontLeft, ...$frontRight, ...$backRight, ...$frontLeft, ...$backRight, ...$backLeft);
            }
        }

        return new self($vertices);
    }

    /** @param list<list<float|int>> $heights Rectangular height samples in Z-row order. */
    public static function heightField(array $heights, float $spacing = 1.0): self
    {
        $rows = count($heights);
        $columns = is_array($heights[0] ?? null) ? count($heights[0]) : 0;
        if (!array_is_list($heights) || $rows < 2 || $columns < 2 || !is_finite($spacing) || $spacing <= 0.0) {
            throw new InvalidArgumentException('Terrain needs a rectangle of at least two samples per side and positive spacing.');
        }
        $points = [];
        foreach ($heights as $row => $line) {
            if (!is_array($line) || !array_is_list($line) || count($line) !== $columns) {
                throw new InvalidArgumentException('Terrain height rows need the same length.');
            }
            foreach ($line as $column => $height) {
                if ((!is_int($height) && !is_float($height)) || !is_finite($height)) {
                    throw new InvalidArgumentException('Terrain heights must be finite numbers.');
                }
                $tint = max(0.0, min(1.0, $height * 0.38 + 0.45));
                $points[$row][$column] = [
                    ($column - ($columns - 1) / 2) * $spacing, $height, ($row - ($rows - 1) / 2) * $spacing,
                    0.21 + $tint * 0.23, 0.34 + $tint * 0.12, 0.24 + $tint * 0.08,
                ];
            }
        }
        $vertices = [];
        for ($z = 0; $z < $rows - 1; ++$z) {
            for ($x = 0; $x < $columns - 1; ++$x) {
                $a = $points[$z + 1][$x];
                $b = $points[$z + 1][$x + 1];
                $c = $points[$z][$x + 1];
                $d = $points[$z][$x];
                array_push($vertices, ...$a, ...$b, ...$c, ...$a, ...$c, ...$d);
            }
        }

        return new self($vertices);
    }

    public static function terrain(int $samples = 33, float $spacing = 0.78, float $height = 1.0, string $shape = 'rolling'): self
    {
        if ($samples < 2 || !is_finite($height) || $height < 0.0 || !in_array($shape, ['rolling', 'hill', 'flat'], true)) {
            throw new InvalidArgumentException('Choose a terrain shape, two or more samples, and a nonnegative height.');
        }
        $radius = ($samples - 1) / 2;
        $heights = [];
        for ($z = -$radius; $z <= $radius; ++$z) {
            $row = [];
            for ($x = -$radius; $x <= $radius; ++$x) {
                $row[] = $height * match ($shape) {
                    'hill' => max(0.0, 1.0 - hypot($x, $z) / $radius) ** 2,
                    'flat' => 0.0,
                    default => sin($x * 0.31) * cos($z * 0.27) * 0.9
                        + sin(($x - $z) * 0.71) * 0.21 + cos(($x + $z) * 0.17) * 0.65,
                };
            }
            $heights[] = $row;
        }
        return self::heightField($heights, $spacing);
    }

    /** @param array{float, float, float}|null $color */
    public static function cube(?array $color = null): self
    {
        $faces = [
            [[4, 5, 6, 7], [0.27, 0.70, 0.96]],
            [[1, 0, 3, 2], [0.68, 0.42, 0.88]],
            [[0, 4, 7, 3], [0.22, 0.76, 0.62]],
            [[5, 1, 2, 6], [0.96, 0.39, 0.34]],
            [[7, 6, 2, 3], [0.99, 0.78, 0.31]],
            [[0, 1, 5, 4], [0.98, 0.53, 0.25]],
        ];

        $vertices = [];
        foreach ($faces as [$faceCorners, $faceColor]) {
            foreach ([0, 1, 2, 0, 2, 3] as $index) {
                array_push($vertices, ...self::CUBE_CORNERS[$faceCorners[$index]], ...($color ?? $faceColor));
            }
        }

        return new self($vertices);
    }
}
