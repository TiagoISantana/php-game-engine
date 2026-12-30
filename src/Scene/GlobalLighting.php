<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use GL\Math\Vec3;

final class GlobalLighting
{
    public bool $enabled = true;
    public bool $shadows = true;
    public float $sunIntensity = 1.65;
    public float $azimuth = 122.0;
    public float $elevation = 50.0;
    /** @var array{float, float, float} */
    public array $sunColor = [1.0, 0.91, 0.80];
    public float $ambientIntensity = 0.48;
    /** @var array{float, float, float} */
    public array $skyColor = [0.70, 0.83, 1.0];
    public ?string $skyImagePath = null;
    /** @var array{float, float, float} */
    public array $groundColor = [0.84, 0.72, 0.61];
    public float $shadowStrength = 0.85;
    public float $shadowSoftness = 1.5;
    /** Optional camera-centered shadow radius for large runtime scenes. */
    public float $shadowDistance = 0.0;
    public float $specular = 0.18;
    public float $exposure = 0.0;
    public float $fogDensity = 0.0;
    /** @var array{float, float, float} */
    public array $fogColor = [0.64, 0.72, 0.82];
    public float $ambientOcclusion = 0.0;
    public float $ssaoRadius = 1.85;
    public float $indirectLight = 0.0;
    public float $ssilRadius = 2.5;
    public float $screenReflections = 0.0;
    public float $ssrDistance = 12.0;
    public float $sdfgiStrength = 0.0;
    public float $sdfgiRange = 10.0;
    public bool $rayTracedShadows = false;
    public float $rayShadowStrength = 1.0;
    public float $rayShadowDistance = 24.0;
    public float $rayShadowLightLimit = 2.0;
    public float $bloom = 0.0;
    public float $vignette = 0.0;
    /** @var array{string, float}|null Runtime sky image and its blend weight. */
    private ?array $skyBlend = null;
    /** @var array{Bounds3D, float}|null Runtime bounds and brightness for indoor lighting. */
    private ?array $lightingVolume = null;

    public function setLightingVolume(?Bounds3D $bounds, float $brightness = 1.0): void
    {
        $this->lightingVolume = $bounds === null ? null : [$bounds, max(0.0, min(1.0, $brightness))];
    }

    /** @return array{Bounds3D, float}|null */
    public function lightingVolume(): ?array
    {
        return $this->lightingVolume;
    }

    public function setSkyBlend(?string $imagePath, float $weight = 0.0): void
    {
        $this->skyBlend = $imagePath === null ? null : [$imagePath, max(0.0, min(1.0, $weight))];
    }

    /** @return array{string, float}|null */
    public function skyBlend(): ?array
    {
        return $this->skyBlend;
    }

    public function __clone(): void
    {
        if ($this->lightingVolume !== null) {
            [$bounds, $brightness] = $this->lightingVolume;
            $this->lightingVolume = [new Bounds3D($bounds->minimum->copy(), $bounds->maximum->copy()), $brightness];
        }
    }

    public function sunDirection(): Vec3
    {
        $azimuth = deg2rad($this->azimuth);
        $elevation = deg2rad($this->elevation);
        $horizontal = cos($elevation);

        return new Vec3(cos($azimuth) * $horizontal, sin($elevation), sin($azimuth) * $horizontal);
    }

    public function reset(): void
    {
        foreach (get_class_vars(self::class) as $property => $value) {
            $this->{$property} = $value;
        }
    }
}
