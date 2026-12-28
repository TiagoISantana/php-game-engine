<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use GL\Math\Mat4;

final class SkinnedMesh3D extends Entity
{
    public function __construct(public readonly Skin3D $skin, public readonly string $skeletonPath, string $name = 'SkinnedMesh3D')
    {
        parent::__construct($skin->mesh, $name);
    }

    /** @return list<Mat4> */
    public function jointMatrices(Scene $scene): array
    {
        $skeleton = $scene->findNode($this->skeletonPath, $this);
        $inverse = $this->inverseModelMatrix();
        if (!$skeleton instanceof Skeleton3D || $inverse === null) {
            return [];
        }
        $matrices = [];
        foreach ($this->skin->joints as $index => $path) {
            $joint = $scene->findNode($path, $skeleton);
            if (!$joint instanceof Bone3D) {
                return [];
            }
            if ($this->skin->inverseBinds !== null) {
                $inverseBind = Mat4::fromArray($this->skin->inverseBinds[$index]);
            } else {
                $rest = $skeleton->restMatrix($joint);
                if ($rest === null || $rest->determinant() === 0.0) {
                    return [];
                }
                $inverseBind = Mat4::inverted($rest);
            }
            $current = $inverse * $joint->modelMatrix();
            $matrices[] = $current * $inverseBind;
        }
        return $matrices;
    }
}
