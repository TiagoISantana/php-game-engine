<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use GameEngine\Project\AssetPath;
use GameEngine\Scene\Node3D;
use GL\Math\Mat4;
use GL\Math\Vec3;
use RuntimeException;

/** @internal Converts COLLADA, FBX and Blender files for the glTF importer. */
final class AssimpImporter
{
    private const BLENDER_EXPORT = <<<'PYTHON'
        import bpy
        import sys

        for armature in bpy.data.armatures:
            if armature.library is None:
                for bone in armature.bones:
                    bone['phpGameEngineBone'] = True

        result = bpy.ops.export_scene.gltf(
            filepath=sys.argv[-1], export_format='GLB', export_apply=True,
            export_animations=True, export_skins=True, export_force_sampling=True, export_morph=False, export_extras=True,
        )
        if 'FINISHED' not in result:
            raise RuntimeError('Blender did not export the scene.')
        PYTHON;

    /** Pass a root to import the scene branch and its animation nodes. */
    public static function load(string $path, ?string $assetDirectory = null, ?Node3D $root = null): array
    {
        $source = realpath($path);
        if ($source === false || !is_file($source) || !is_readable($source)) {
            throw new RuntimeException('Could not open ' . basename($path) . '.');
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return AssetImportTool::withOutput('model.glb', static function (string $target) use ($source, $extension, $assetDirectory, $root): array {
            $rootTransform = self::convert($source, $target, $extension);
            $warning = null;
            $directory = dirname($source);
            $materials = [];
            $sidecar = $directory . DIRECTORY_SEPARATOR . pathinfo($source, PATHINFO_FILENAME) . '.mtl';
            if ($extension === 'blend' && is_file($sidecar)) {
                $importTexture = $assetDirectory === null ? null : static fn (string $image): string => ImportedTexture::fromPath($image, $assetDirectory);
                $library = ObjMaterialLibrary::load([basename($sidecar)], $directory, $importTexture);
                $materials = array_map(ObjMaterialLibrary::surface(...), array_filter($library['materials'],
                    static fn (array $item): bool => is_file($item['material']->albedoTexturePath ?? '')));
                $warning = $library['warning'];
            }
            $resolveImage = static function (?string $uri, ?string $bytes) use ($directory, $assetDirectory, &$warning): ?string {
                try {
                    if ($uri === null || strncasecmp($uri, 'data:', 5) === 0) {
                        if ($bytes !== null && $assetDirectory !== null) {
                            return ImportedTexture::store($bytes, $assetDirectory);
                        }
                        $warning ??= 'Embedded textures need readable PNG or JPEG images.';
                        return null;
                    }
                    $path = self::texturePath($uri, $directory);
                    if ($path === null) {
                        $warning ??= 'Missing or unsupported model texture.';
                        return null;
                    }
                    return $assetDirectory === null ? $path : ImportedTexture::fromPath($path, $assetDirectory);
                } catch (RuntimeException $error) {
                    $warning ??= $error->getMessage();
                    return null;
                }
            };
            if ($root === null) {
                return ['meshes' => GltfImporter::load($target, $resolveImage, $materials, $rootTransform), 'warning' => $warning];
            }
            $model = GltfImporter::loadBranch($target, $root, $resolveImage, $materials, $rootTransform, includeRig: $extension !== 'fbx');
            if ($extension === 'blend' && $rootTransform !== null) {
                $warning ??= 'Install Blender to import Blender armatures and animations.';
            }
            return $model + ['warning' => $warning];
        });
    }

    private static function convert(string $source, string $target, string $extension): ?Mat4
    {
        if ($extension === 'blend') {
            $locations = PHP_OS_FAMILY === 'Darwin' ? ['/Applications/Blender.app/Contents/MacOS/Blender'] : [];
            $blender = AssetImportTool::find('blender', $locations);
            if ($blender !== null) {
                AssetImportTool::run([$blender, '--background', '--factory-startup', '--disable-autoexec', $source,
                    '--python-exit-code', '1', '--python-expr', self::BLENDER_EXPORT, '--', $target], $source, $target);
                return null;
            }
        }
        $assimp = AssetImportTool::find('assimp');
        if ($assimp === null) {
            $instruction = PHP_OS_FAMILY === 'Darwin' ? 'Run brew install assimp.' : 'Install Assimp and add it to PATH.';
            throw new RuntimeException($extension === 'blend' ? 'Install Blender or Assimp to import a .blend file.' : 'DAE and FBX import needs Assimp. ' . $instruction);
        }

        $command = [$assimp, 'export', $source, $target, '-fglb2', '-tri'];
        if ($extension === 'fbx') {
            // Convert FBX units to metres. Assimp applies COLLADA units during import.
            $command[] = '-gs';
        }
        try {
            AssetImportTool::run($command, $source, $target);
        } catch (RuntimeException $error) {
            if ($extension === 'blend') {
                throw new RuntimeException($error->getMessage() . ' Install Blender for newer .blend files.', previous: $error);
            }
            throw $error;
        }
        if ($extension !== 'blend') {
            return null;
        }
        // Assimp's Blender reader preserves Blender's Z-up coordinates.
        $rootTransform = new Mat4();
        $rootTransform->rotate(-M_PI_2, new Vec3(1.0, 0.0, 0.0));
        return $rootTransform;
    }

    private static function texturePath(string $uri, string $directory): ?string
    {
        $path = str_replace('\\', '/', rawurldecode($uri));
        $path = preg_replace('~^file://(?:localhost)?~i', '', $path);
        $path = preg_replace('~^/([a-z]:/)~i', '$1', $path);
        if ($path === '' || str_contains($path, "\0") || preg_match('~^(?![a-z]:/)[a-z][a-z0-9+.-]*:~i', $path)) {
            return null;
        }
        $file = basename($path);
        if (!in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg', 'bmp', 'gif', 'xcf'], true)) {
            return null;
        }

        $candidates = str_starts_with($path, '//') ? [] : [AssetPath::absolute($path, $directory)];
        $candidates[] = $directory . '/' . $file;
        foreach ([$directory, dirname($directory)] as $folder) {
            $candidates[] = $folder . '/Textures/' . $file;
            $candidates[] = $folder . '/textures/' . $file;
        }
        foreach ($candidates as $candidate) {
            $resolved = realpath($candidate);
            if ($resolved !== false && is_file($resolved) && is_readable($resolved)) {
                return $resolved;
            }
        }

        return null;
    }
}
