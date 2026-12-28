<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use InvalidArgumentException;

/** Vertex weights and joint paths for a mesh authored in skeleton rest space. */
final class Skin3D
{
    public const MAX_JOINTS = 48;

    /**
     * @param list<string> $joints
     * @param list<list<array{int, float}>> $weights
     * @param list<list<float>>|null $inverseBinds Imported mesh-to-joint bind transforms in column order.
     */
    public function __construct(
        public readonly Mesh $mesh,
        public readonly array $joints,
        public readonly array $weights,
        public readonly ?array $inverseBinds = null,
    ) {
        if (!array_is_list($joints) || $joints === [] || count($joints) > self::MAX_JOINTS
            || !array_is_list($weights) || count($weights) !== intdiv(count($mesh->vertices), Mesh::COMPONENTS_PER_VERTEX)) {
            throw new InvalidArgumentException('A skin needs joint paths and weights for every mesh vertex.');
        }
        foreach ($joints as $joint) {
            if (!is_string($joint) || trim($joint) === '') {
                throw new InvalidArgumentException('Joint paths must be nonempty.');
            }
        }
        if ($inverseBinds !== null) {
            if (!array_is_list($inverseBinds) || count($inverseBinds) !== count($joints)) {
                throw new InvalidArgumentException('A skin needs an inverse bind matrix for each joint.');
            }
            foreach ($inverseBinds as $matrix) {
                if (!is_array($matrix) || !array_is_list($matrix) || count($matrix) !== 16) {
                    throw new InvalidArgumentException('An inverse bind needs sixteen matrix values.');
                }
                foreach ($matrix as $value) {
                    if ((!is_int($value) && !is_float($value)) || !is_finite($value)) {
                        throw new InvalidArgumentException('An inverse bind needs finite matrix values.');
                    }
                }
            }
        }
        foreach ($weights as $influences) {
            if ($influences === [] && $inverseBinds !== null) {
                continue;
            }
            if (!is_array($influences) || !array_is_list($influences) || $influences === [] || count($influences) > 4) {
                throw new InvalidArgumentException('Each vertex needs one to four joint weights.');
            }
            $total = 0.0;
            foreach ($influences as $influence) {
                if (!is_array($influence) || !array_is_list($influence) || count($influence) !== 2 || !is_int($influence[0])
                    || !isset($joints[$influence[0]]) || (!is_int($influence[1]) && !is_float($influence[1]))
                    || !is_finite($influence[1]) || $influence[1] < 0.0) {
                    throw new InvalidArgumentException('A weight needs a joint index and a finite nonnegative value.');
                }
                $total += $influence[1];
            }
            if ($total <= 0.0 || !is_finite($total)) {
                throw new InvalidArgumentException('Vertex weights need a positive total.');
            }
        }
    }

    /** @return list<float> Interleaved position, color, four joint indices, and four normalized weights. */
    public function vertexData(): array
    {
        $vertices = [];
        foreach ($this->weights as $vertex => $influences) {
            $ids = $normalized = [0.0, 0.0, 0.0, 0.0];
            $total = array_sum(array_column($influences, 1));
            foreach ($influences as $index => [$joint, $weight]) {
                $ids[$index] = (float) $joint;
                $normalized[$index] = $weight / $total;
            }
            $data = array_slice($this->mesh->vertices, $vertex * Mesh::COMPONENTS_PER_VERTEX, Mesh::COMPONENTS_PER_VERTEX);
            array_push($vertices, ...$data, ...$ids, ...$normalized);
        }
        return $vertices;
    }
}
