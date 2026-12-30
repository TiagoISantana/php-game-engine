<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use Closure;
use Generator;
use GL\Buffer\FloatBuffer;

/** @internal Writes a depth-first BVH with relative offsets that skip entire subtrees. */
final class RayShadowBvh
{
    /** @param list<array{array, array, mixed}> $items */
    public static function write(array $items, FloatBuffer $buffer, int $leafSize, Closure $writeItem): Generator
    {
        $count = count($items);
        $low = [INF, INF, INF];
        $high = [-INF, -INF, -INF];
        foreach ($items as $i => [$minimum, $maximum]) {
            for ($axis = 0; $axis < 3; ++$axis) {
                $low[$axis] = min($low[$axis], $minimum[$axis]);
                $high[$axis] = max($high[$axis], $maximum[$axis]);
            }
            if (($i & 127) === 127) {
                yield;
            }
        }
        $start = $buffer->size();
        $leaf = $count <= $leafSize;
        $buffer->pushArray([...$low, 0.0, ...$high, $leaf ? (float) $count : 0.0]);
        if ($leaf) {
            foreach ($items as [, , $item]) {
                $writeItem($buffer, $item);
            }
        } else {
            $lengths = [$high[0] - $low[0], $high[1] - $low[1], $high[2] - $low[2]];
            $axis = array_search(max($lengths), $lengths, true);
            $middle = $low[$axis] + $high[$axis];
            $left = $right = [];
            foreach ($items as $i => $item) {
                if ($item[0][$axis] + $item[1][$axis] < $middle) {
                    $left[] = $item;
                } else {
                    $right[] = $item;
                }
                if (($i & 127) === 127) {
                    yield;
                }
            }
            if (min(count($left), count($right)) < max(1, intdiv($count, 8))) {
                $half = intdiv($count, 2);
                $left = array_slice($items, 0, $half);
                $right = array_slice($items, $half);
            }
            yield from self::write($left, $buffer, $leafSize, $writeItem);
            yield from self::write($right, $buffer, $leafSize, $writeItem);
        }
        $buffer[$start + 3] = (float) intdiv($buffer->size() - $start, 4);
    }

    public const SHADER = <<<'SHADER'
        #ifdef __METAL_VERSION__
        #define vec3 float3
        #define vec4 float4
        #define RAY_PARAMS , const device float4 *rayMeshes, const device float4 *rayInstances
        #define RAY_ARGS , rayMeshes, rayInstances
        #define RAY_MESH(i) rayMeshes[i]
        #define RAY_INSTANCE(i) rayInstances[i]
        #else
        uniform samplerBuffer rayMeshes;
        uniform samplerBuffer rayInstances;
        #define RAY_PARAMS
        #define RAY_ARGS
        #define RAY_MESH(i) texelFetch(rayMeshes, i)
        #define RAY_INSTANCE(i) texelFetch(rayInstances, i)
        #endif

        vec3 rayInverse(vec3 delta) {
            return mix(vec3(-1.0), vec3(1.0), step(vec3(0.0), delta)) / max(abs(delta), vec3(0.00000001));
        }

        bool rayIntersectsBounds(vec3 start, vec3 inverse, vec3 low, vec3 high) {
            vec3 a = (low - start) * inverse, b = (high - start) * inverse;
            vec3 entry = min(a, b), exit = max(a, b);
            return max(0.0f, max(entry.x, max(entry.y, entry.z))) <= min(1.0f, min(exit.x, min(exit.y, exit.z)));
        }

        bool rayIntersectsTriangle(vec3 start, vec3 delta, vec3 corner, vec3 edge1, vec3 edge2) {
            vec3 p = cross(delta, edge2);
            float det = dot(edge1, p);
            if (abs(det) <= 0.00000001) return false;
            vec3 offset = start - corner;
            float u = dot(offset, p) / det;
            if (u < 0.0 || u > 1.0) return false;
            vec3 q = cross(offset, edge1);
            float v = dot(delta, q) / det;
            float t = dot(edge2, q) / det;
            return v >= 0.0 && u + v <= 1.0 && t > 0.00001 && t < 0.99999;
        }

        bool rayHitsMesh(vec3 start, vec3 delta, int node, int end RAY_PARAMS) {
            vec3 inverse = rayInverse(delta);
            while (node < end) {
                vec4 low = RAY_MESH(node), high = RAY_MESH(node + 1);
                if (!rayIntersectsBounds(start, inverse, low.xyz, high.xyz)) {
                    node += int(low.w);
                    continue;
                }
                int count = int(high.w);
                if (count == 0) {
                    node += 2;
                    continue;
                }
                for (int i = node + 2; i < node + 2 + 3 * count; i += 3) {
                    if (rayIntersectsTriangle(start, delta, RAY_MESH(i).xyz, RAY_MESH(i + 1).xyz, RAY_MESH(i + 2).xyz)) return true;
                }
                node += int(low.w);
            }
            return false;
        }

        bool rayShadowBlocked(vec3 start, vec3 endPoint, int end RAY_PARAMS) {
            vec3 delta = endPoint - start;
            vec3 inverse = rayInverse(delta);
            int node = 0;
            while (node < end) {
                vec4 low = RAY_INSTANCE(node), high = RAY_INSTANCE(node + 1);
                if (!rayIntersectsBounds(start, inverse, low.xyz, high.xyz)) {
                    node += int(low.w);
                    continue;
                }
                int count = int(high.w);
                if (count == 0) {
                    node += 2;
                    continue;
                }
                for (int i = node + 2; i < node + 2 + 4 * count; i += 4) {
                    vec4 x = RAY_INSTANCE(i), y = RAY_INSTANCE(i + 1), z = RAY_INSTANCE(i + 2);
                    vec4 roots = RAY_INSTANCE(i + 3);
                    vec4 point = vec4(start, 1.0);
                    vec3 localStart = vec3(dot(x, point), dot(y, point), dot(z, point));
                    vec3 localDelta = vec3(dot(x.xyz, delta), dot(y.xyz, delta), dot(z.xyz, delta));
                    if (rayHitsMesh(localStart, localDelta, int(roots.x), int(roots.y) RAY_ARGS)) return true;
                }
                node += int(low.w);
            }
            return false;
        }

        #ifdef __METAL_VERSION__
        #undef vec3
        #undef vec4
        #endif
        SHADER;
}
