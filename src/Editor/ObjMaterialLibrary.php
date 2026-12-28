<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Project\AssetPath;
use GameEngine\Scene\Material3D;
use RuntimeException;

/** @internal Imports the diffuse color and texture settings of Wavefront materials. */
final class ObjMaterialLibrary
{
    /**
     * @param list<string> $references
     * @param (Closure(string): string)|null $texturePath
     * @return array{materials: array<string, array{material: Material3D, scale: array{float, float}, offset: array{float, float}}>, warning: ?string}
     */
    public static function load(array $references, string $directory, ?Closure $texturePath = null): array
    {
        $materials = [];
        $warning = null;
        foreach ($references as $reference) {
            try {
                $whole = self::assetPath($reference, $directory);
            } catch (RuntimeException $error) {
                $warning ??= $error->getMessage();
                continue;
            }
            // Some exporters leave a single library filename with spaces unquoted.
            $paths = is_file($whole) ? [[$reference, 0]] : self::words($reference);
            foreach ($paths as [$name]) {
                try {
                    self::read(self::assetPath($name, $directory), $materials, $warning, $texturePath);
                } catch (RuntimeException $error) {
                    $warning ??= $error->getMessage();
                }
            }
        }
        return ['materials' => $materials, 'warning' => $warning];
    }

    /** @param (Closure(string): string)|null $texturePath */
    public static function loadFile(string $path, ?Closure $texturePath = null): array
    {
        $source = realpath($path);
        if ($source === false || !is_file($source)) {
            throw new RuntimeException('Could not open the MTL file.');
        }
        $materials = [];
        $warning = null;
        self::read($source, $materials, $warning, $texturePath);
        return ['materials' => $materials, 'warning' => $warning];
    }

    /** @param array{material: Material3D, scale: array{float, float}, offset: array{float, float}} $definition */
    public static function surface(array $definition): Material3D
    {
        $material = $definition['material'];
        return new Material3D($material->albedo, albedoTexturePath: $material->albedoTexturePath,
            albedoTextureClamp: $material->albedoTextureClamp, albedoUvTransform: [...$definition['scale'], ...$definition['offset']]);
    }

    private static function read(string $path, array &$materials, ?string &$warning, ?Closure $texturePath): void
    {
        $definitions = [];
        $name = '';
        foreach (WavefrontText::records($path, 'MTL') as [$directive, $value, $line]) {
            $directive = strtolower($directive);
            if ($directive === 'newmtl') {
                $name = WavefrontText::unquote($value);
                if ($name !== '') {
                    $definitions[$name] = [];
                }
            } elseif ($name !== '' && ($directive === 'kd' || $directive === 'map_kd')) {
                try {
                    if ($directive === 'kd') {
                        $definitions[$name]['color'] = self::diffuseColor($value);
                    } else {
                        $map = self::diffuseMap($value, dirname($path));
                        if ($texturePath !== null) {
                            $map[0] = $texturePath($map[0]);
                        }
                        $definitions[$name]['map'] = $map;
                    }
                } catch (RuntimeException $error) {
                    $warning ??= basename($path) . " line $line - " . $error->getMessage();
                }
            }
        }
        foreach ($definitions as $name => $definition) {
            [$texture, $scale, $offset, $clamp] = $definition['map'] ?? [null, [1.0, 1.0], [0.0, 0.0], false];
            $color = $definition['color'] ?? ($texture === null ? Material3D::DEFAULT_ALBEDO : [1.0, 1.0, 1.0]);
            $materials[$name] = [
                'material' => new Material3D($color, albedoTexturePath: $texture, albedoTextureClamp: $clamp),
                'scale' => $scale,
                'offset' => $offset,
            ];
        }
    }

    /** @return array{float, float, float} */
    private static function diffuseColor(string $value): array
    {
        $channels = preg_split('/\s+/', $value);
        if (count($channels) !== 3) {
            throw new RuntimeException('Kd needs three color channels.');
        }
        foreach ($channels as &$channel) {
            if (!is_numeric($channel) || !is_finite((float) $channel)) {
                throw new RuntimeException('Invalid Kd color.');
            }
            $channel = max(0.0, min(1.0, (float) $channel)) ** (1.0 / 2.2);
        }
        return $channels;
    }

    /** @return array{string, array{float, float}, array{float, float}, bool} */
    private static function diffuseMap(string $value, string $directory): array
    {
        $words = self::words($value);
        $index = 0;
        $scale = [1.0, 1.0];
        $offset = [0.0, 0.0];
        $clamp = false;
        while (str_starts_with($words[$index][0] ?? '', '-')) {
            $option = strtolower($words[$index++][0]);
            if (in_array($option, ['-s', '-o', '-t'], true)) {
                $vector = self::mapVector($words, $index, $option === '-s' ? 1.0 : 0.0);
                if ($option === '-s') {
                    $scale = $vector;
                } elseif ($option === '-o') {
                    $offset = $vector;
                }
            } elseif ($option === '-clamp') {
                $mode = strtolower($words[$index++][0] ?? '');
                if (!in_array($mode, ['on', 'off'], true)) {
                    throw new RuntimeException('Expected on or off after map_Kd -clamp.');
                }
                $clamp = $mode === 'on';
            } else {
                $index += match ($option) {
                    '-mm' => 2,
                    '-blendu', '-blendv', '-boost', '-bm', '-cc', '-colorspace', '-imfchan', '-texres', '-type' => 1,
                    default => throw new RuntimeException("Unsupported map_Kd option $option."),
                };
            }
        }
        if (!isset($words[$index])) {
            throw new RuntimeException('map_Kd needs an image path.');
        }
        $path = self::assetPath(substr($value, $words[$index][1]), $directory);
        return [$path, $scale, $offset, $clamp];
    }

    /** @return array{float, float} */
    private static function mapVector(array $words, int &$index, float $default): array
    {
        $values = [];
        for ($axis = 0; $axis < 3 && isset($words[$index]) && is_numeric($words[$index][0]); ++$axis) {
            $value = (float) $words[$index++][0];
            if (!is_finite($value)) {
                throw new RuntimeException('Invalid map_Kd coordinate transform.');
            }
            $values[] = $value;
        }
        if ($values === []) {
            throw new RuntimeException('Missing map_Kd coordinate transform.');
        }
        return [$values[0], $values[1] ?? $default];
    }

    /** @return list<array{string, int}> Path or option tokens and their byte offsets. */
    private static function words(string $value): array
    {
        preg_match_all('~"[^"]*"|\x27[^\x27]*\x27|(?:\\\\[ \t]|[^\s])+~', $value, $matches, PREG_OFFSET_CAPTURE);
        return $matches[0];
    }

    private static function assetPath(string $value, string $directory): string
    {
        $path = str_replace('\\', '/', str_replace('\\ ', ' ', WavefrontText::unquote(trim($value))));
        $absolute = AssetPath::absolute($path, $directory);
        return realpath($absolute) ?: $absolute;
    }
}
