<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use InvalidArgumentException;

/** Immutable surface resource shared by scene instances. */
final class Material3D
{
    public const DEFAULT_ALBEDO = [0.72, 0.76, 0.82];
    public const DEFAULT_UV_TRANSFORM = [1.0, 1.0, 0.0, 0.0];

    /**
     * @param array{float, float, float} $albedo
     * @param array{float, float, float, float} $albedoUvTransform U/V scale followed by U/V offset.
     */
    public function __construct(
        public readonly array $albedo = self::DEFAULT_ALBEDO,
        public readonly float $roughness = 0.45,
        public readonly float $metallic = 0.0,
        public readonly float $emission = 0.0,
        public readonly ?string $shaderSource = null,
        public readonly ?VisualShader $visualShader = null,
        public readonly ?string $albedoTexturePath = null,
        public readonly bool $albedoTextureClamp = false,
        public readonly array $albedoUvTransform = self::DEFAULT_UV_TRANSFORM,
    ) {
        if (!array_is_list($albedo) || count($albedo) !== 3) {
            throw new InvalidArgumentException('Albedo needs three color channels.');
        }
        foreach ([...$albedo, $roughness, $metallic] as $value) {
            if ((!is_int($value) && !is_float($value)) || !is_finite($value) || $value < 0.0 || $value > 1.0) {
                throw new InvalidArgumentException('Color, roughness, and metallic values use the 0 to 1 range.');
            }
        }
        if (!is_finite($emission) || $emission < 0.0 || $emission > 8.0) {
            throw new InvalidArgumentException('Emission uses the 0 to 8 range.');
        }
        if ($shaderSource !== null && $visualShader !== null) {
            throw new InvalidArgumentException('A material needs a single shader source.');
        }
        if ($albedoTexturePath === '' || ($albedoTexturePath !== null && str_contains($albedoTexturePath, "\0"))) {
            throw new InvalidArgumentException('Invalid albedo texture path.');
        }
        if (!array_is_list($albedoUvTransform) || count($albedoUvTransform) !== 4) {
            throw new InvalidArgumentException('The albedo UV transform needs two scale and two offset coordinates.');
        }
        foreach ($albedoUvTransform as $coordinate) {
            if ((!is_int($coordinate) && !is_float($coordinate)) || !is_finite($coordinate)) {
                throw new InvalidArgumentException('Invalid albedo UV transform.');
            }
        }
    }

    public function shader(): ?string
    {
        return $this->shaderSource ?? $this->visualShader?->source();
    }
}
