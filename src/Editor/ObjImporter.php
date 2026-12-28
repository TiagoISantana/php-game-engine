<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Scene\Material3D;
use GameEngine\Scene\Mesh;
use RuntimeException;

/** @internal Loads Wavefront OBJ geometry on a shared grid-sized scale. */
final class ObjImporter
{
    private const COLOR = [0.68, 0.71, 0.75];
    private const EPSILON = 1e-12;

    public static function load(string $path): Mesh
    {
        return self::buildParts(self::readGeometry($path))[0]['mesh'];
    }

    /**
     * @param (Closure(string): string)|null $texturePath
     * @return array{parts: list<array{name: string, mesh: Mesh, material: ?Material3D}>, warning: ?string}
     */
    public static function loadModel(string $path, ?Closure $texturePath = null): array
    {
        $geometry = self::readGeometry($path);
        $libraries = $geometry['libraries'];
        if ($libraries === [] && $geometry['faceMaterials'] !== []) {
            $sidecar = pathinfo($path, PATHINFO_FILENAME) . '.mtl';
            if (is_file($geometry['directory'] . DIRECTORY_SEPARATOR . $sidecar)) {
                $libraries[] = $sidecar;
            }
        }
        ['materials' => $materials, 'warning' => $warning] = ObjMaterialLibrary::load($libraries, $geometry['directory'], $texturePath);
        $parts = self::buildParts($geometry, $materials);
        foreach ($parts as ['name' => $name, 'material' => $material]) {
            if ($name !== '' && $material === null) {
                $warning ??= "OBJ material $name was not found";
            }
        }
        return ['parts' => $parts, 'warning' => $warning];
    }

    private static function readGeometry(string $path): array
    {
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'obj') {
            throw new RuntimeException('Choose an .obj file');
        }
        $localPath = realpath($path);
        if ($localPath === false) {
            throw new RuntimeException('Could not open OBJ file');
        }

        $positions = $triangles = $texcoords = $textureIndices = $faceMaterials = $libraries = [];
        $material = '';
        $memoryLimit = self::memoryLimit();
        foreach (WavefrontText::records($localPath, 'OBJ') as [$directive, $value, $lineNumber]) {
            // Reserve space for array growth and the expanded triangle buffers.
            $meshBytes = 2 * 16 * (Mesh::COMPONENTS_PER_VERTEX * count($triangles) + 2 * count($textureIndices));
            $sourceBytes = 16 * (count($positions) + count($texcoords) + count($textureIndices) + count($faceMaterials));
            if ($memoryLimit > 0 && memory_get_usage() + max($sourceBytes, $meshBytes) + 8 * 1024 * 1024 > $memoryLimit) {
                throw new RuntimeException('OBJ exceeds available PHP memory');
            }
            if ($directive === 'usemtl') {
                $material = WavefrontText::unquote($value);
            } elseif ($directive === 'mtllib' && $value !== '') {
                $libraries[] = $value;
            } elseif ($directive === 'v' || $directive === 'vt' || $directive === 'f') {
                $fields = $value === '' ? [] : preg_split('/\s+/', $value);
                if ($directive === 'v') {
                    array_push($positions, ...self::position($fields, $lineNumber));
                } elseif ($directive === 'vt') {
                    $u = $fields[0] ?? '';
                    $v = $fields[1] ?? '0';
                    if (!is_numeric($u) || !is_numeric($v) || !is_finite((float) $u) || !is_finite((float) $v)) {
                        throw new RuntimeException("Invalid UV at line $lineNumber");
                    }
                    array_push($texcoords, (float) $u, (float) $v);
                } else {
                    $face = self::face($fields, intdiv(count($positions), 3), intdiv(count($texcoords), 2), $lineNumber);
                    foreach (self::triangulate($face, $positions, $lineNumber) as $index => [$position, $texture]) {
                        $corner = count($triangles);
                        if ($texture !== null) {
                            $textureIndices[$corner] = $texture;
                        }
                        if ($index % 3 === 0 && $material !== '') {
                            $faceMaterials[$corner] = $material;
                        }
                        $triangles[] = $position;
                    }
                }
            }
        }

        return ['directory' => dirname($localPath), 'positions' => $positions, 'triangles' => $triangles,
            'texcoords' => $texcoords, 'textureIndices' => $textureIndices, 'faceMaterials' => $faceMaterials, 'libraries' => $libraries];
    }

    /** @param list<string> $fields @return array{float, float, float} */
    private static function position(array $fields, int $line): array
    {
        $position = [];
        for ($axis = 0; $axis < 3; ++$axis) {
            $value = $fields[$axis] ?? '';
            if (!is_numeric($value) || !is_finite((float) $value)) {
                throw new RuntimeException("Invalid vertex at line $line");
            }
            $position[] = (float) $value;
        }

        return $position;
    }

    /** @param list<string> $fields @return list<array{int, ?int}> Position and UV offsets for each corner. */
    private static function face(array $fields, int $vertexCount, int $textureCount, int $line): array
    {
        if (count($fields) < 3) {
            throw new RuntimeException("Incomplete face at line $line");
        }
        $face = [];
        foreach ($fields as $field) {
            if (!preg_match('/^([+-]?\d+)(?:\/(?:([+-]?\d+)(?:\/[+-]?\d+)?|\/[+-]?\d+))?$/D', $field, $matches)) {
                throw new RuntimeException("Invalid face at line $line");
            }
            $reference = (int) $matches[1];
            $index = $reference < 0 ? $vertexCount + $reference : $reference - 1;
            if ($index < 0 || $index >= $vertexCount) {
                throw new RuntimeException("Vertex out of range at line $line");
            }
            $offset = 3 * $index;
            $texture = null;
            if (($matches[2] ?? '') !== '') {
                $reference = (int) $matches[2];
                $index = $reference < 0 ? $textureCount + $reference : $reference - 1;
                if ($index < 0 || $index >= $textureCount) {
                    throw new RuntimeException("UV out of range at line $line");
                }
                $texture = 2 * $index;
            }
            if ($face === [] || $face[array_key_last($face)][0] !== $offset) {
                $face[] = [$offset, $texture];
            }
        }
        if ($face[0][0] === $face[array_key_last($face)][0]) {
            array_pop($face);
        }

        return $face;
    }

    /** @param list<array{int, ?int}> $face @param list<float> $positions @return list<array{int, ?int}> */
    private static function triangulate(array $face, array $positions, int $line): array
    {
        if (count($face) <= 3) {
            return count($face) === 3 ? $face : [];
        }

        // Project onto the plane where the polygon has the greatest area.
        $points = [];
        $span = 0.0;
        $origin = $face[0][0];
        foreach ($face as [$offset]) {
            $x = $positions[$offset] - $positions[$origin];
            $y = $positions[$offset + 1] - $positions[$origin + 1];
            $z = $positions[$offset + 2] - $positions[$origin + 2];
            $span = max($span, abs($x), abs($y), abs($z));
            $points[] = [$x, $y, $z];
        }
        if (!is_finite($span)) {
            throw new RuntimeException("Coordinates too large at line $line");
        }
        if ($span === 0.0) {
            return [];
        }

        $area = [0.0, 0.0, 0.0];
        $planes = [[1, 2], [2, 0], [0, 1]];
        foreach ($points as $i => $point) {
            $next = $points[($i + 1) % count($points)];
            foreach ($planes as $axis => [$u, $v]) {
                $area[$axis] += ($point[$u] / $span) * ($next[$v] / $span)
                    - ($point[$v] / $span) * ($next[$u] / $span);
            }
        }
        $magnitudes = array_map('abs', $area);
        $axis = array_search(max($magnitudes), $magnitudes, true);
        if ($magnitudes[$axis] <= self::EPSILON) {
            return [];
        }
        [$u, $v] = $planes[$axis];
        $side = $area[$axis] > 0.0 ? 1.0 : -1.0;
        $projected = array_map(static fn (array $p): array => [$p[$u] / $span, $side * ($p[$v] / $span)], $points);

        // Clip convex corners that contain no other vertices so concave faces keep their shape.
        $remaining = array_keys($face);
        $triangles = [];
        while (($count = count($remaining)) >= 3) {
            foreach ($remaining as $i => $b) {
                $a = $remaining[($i + $count - 1) % $count];
                $c = $remaining[($i + 1) % $count];
                $turn = self::cross($projected[$a], $projected[$b], $projected[$c]);
                if (abs($turn) <= self::EPSILON) {
                    array_splice($remaining, $i, 1);
                    continue 2;
                }
                if ($turn < 0.0) {
                    continue;
                }
                foreach ($remaining as $p) {
                    if ($p !== $a && $p !== $b && $p !== $c
                        && self::cross($projected[$a], $projected[$b], $projected[$p]) >= -self::EPSILON
                        && self::cross($projected[$b], $projected[$c], $projected[$p]) >= -self::EPSILON
                        && self::cross($projected[$c], $projected[$a], $projected[$p]) >= -self::EPSILON) {
                        continue 2;
                    }
                }
                array_push($triangles, $face[$a], $face[$b], $face[$c]);
                array_splice($remaining, $i, 1);
                continue 2;
            }

            throw new RuntimeException("Could not triangulate face at line $line");
        }

        return $triangles;
    }

    private static function cross(array $a, array $b, array $c): float
    {
        return ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]);
    }

    /**
     * @param array<string, array{material: Material3D, scale: array{float, float}, offset: array{float, float}}>|null $materials
     * @return list<array{name: string, mesh: Mesh, material: ?Material3D}>
     */
    private static function buildParts(array $geometry, ?array $materials = null): array
    {
        ['positions' => $positions, 'triangles' => $triangles, 'texcoords' => $texcoords,
            'textureIndices' => $textureIndices, 'faceMaterials' => $faceMaterials] = $geometry;
        if ($triangles === []) {
            throw new RuntimeException('OBJ has no surface faces');
        }

        $minimum = [INF, INF, INF];
        $maximum = [-INF, -INF, -INF];
        foreach ($triangles as $offset) {
            for ($axis = 0; $axis < 3; ++$axis) {
                $value = $positions[$offset + $axis];
                $minimum[$axis] = min($minimum[$axis], $value);
                $maximum[$axis] = max($maximum[$axis], $value);
            }
        }
        $extent = max($maximum[0] - $minimum[0], $maximum[1] - $minimum[1], $maximum[2] - $minimum[2]);
        if (!is_finite($extent) || $extent <= 0.0) {
            throw new RuntimeException('OBJ has invalid bounds');
        }

        $groups = [];
        $count = count($triangles);
        for ($i = 0; $i < $count; $i += 3) {
            $points = [];
            for ($corner = 0; $corner < 3; ++$corner) {
                $offset = $triangles[$i + $corner];
                $point = [];
                for ($axis = 0; $axis < 3; ++$axis) {
                    $point[] = 2.0 * (($positions[$offset + $axis] - $minimum[$axis]) / $extent)
                        - ($maximum[$axis] - $minimum[$axis]) / $extent;
                }
                $points[] = $point;
            }
            [$a, $b, $c] = $points;
            $xy = self::cross([$a[0], $a[1]], [$b[0], $b[1]], [$c[0], $c[1]]);
            $yz = self::cross([$a[1], $a[2]], [$b[1], $b[2]], [$c[1], $c[2]]);
            $zx = self::cross([$a[2], $a[0]], [$b[2], $b[0]], [$c[2], $c[0]]);
            if ($xy === 0.0 && $yz === 0.0 && $zx === 0.0) {
                continue;
            }
            $name = $materials === null ? '' : ($faceMaterials[$i] ?? '');
            $definition = $materials[$name] ?? null;
            $material = $definition['material'] ?? null;
            $hasUv = isset($textureIndices[$i], $textureIndices[$i + 1], $textureIndices[$i + 2]);
            // Faces that need projection should not discard UVs on the other faces of a textured material.
            $key = ($material?->albedoTexturePath !== null && !$hasUv ? 'projected:' : 'mesh:') . $name;
            $groups[$key] ??= ['name' => $name, 'material' => $material, 'vertices' => [], 'uvs' => []];
            $group =& $groups[$key];
            if (!$hasUv) {
                $group['uvs'] = null;
            }
            [$scaleU, $scaleV] = $definition['scale'] ?? [1.0, 1.0];
            [$offsetU, $offsetV] = $definition['offset'] ?? [0.0, 0.0];
            foreach ($points as $corner => $point) {
                array_push($group['vertices'], ...$point, ...self::COLOR);
                if ($group['uvs'] !== null) {
                    $texture = $textureIndices[$i + $corner];
                    array_push($group['uvs'], $texcoords[$texture] * $scaleU + $offsetU, $texcoords[$texture + 1] * $scaleV + $offsetV);
                }
            }
            unset($group);
        }
        if ($groups === []) {
            throw new RuntimeException('OBJ has no surface faces');
        }

        $parts = [];
        foreach ($groups as ['name' => $name, 'material' => $material, 'vertices' => $vertices, 'uvs' => $uvs]) {
            $parts[] = ['name' => $name, 'mesh' => new Mesh($vertices, $uvs), 'material' => $material];
        }
        return $parts;
    }

    private static function memoryLimit(): int
    {
        $limit = trim((string) ini_get('memory_limit'));
        $unit = match (strtolower(substr($limit, -1))) {
            'k' => 1024,
            'm' => 1024 ** 2,
            'g' => 1024 ** 3,
            default => 1,
        };

        return (int) $limit * $unit;
    }
}
