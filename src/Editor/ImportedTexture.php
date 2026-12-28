<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use RuntimeException;

/** @internal Stores converted and embedded images as ordinary project textures. */
final class ImportedTexture
{
    public static function fromPath(string $path, string $directory): string
    {
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'xcf') {
            return $path;
        }
        $source = realpath($path);
        $header = $source !== false && is_file($source) ? @file_get_contents($source, false, null, 0, 22) : false;
        if ($header === false || strlen($header) !== 22 || !str_starts_with($header, 'gimp xcf ')) {
            throw new RuntimeException('Could not read the GIMP XCF image.');
        }
        $size = unpack('Nwidth/Nheight', $header, 14);
        if ($size['width'] < 1 || $size['height'] < 1) {
            throw new RuntimeException('Invalid XCF canvas dimensions.');
        }
        $magick = AssetImportTool::find('magick');
        if ($magick === null) {
            throw new RuntimeException('XCF import needs ImageMagick 7 on PATH.');
        }

        return AssetImportTool::withOutput('texture.png', static function (string $output) use ($magick, $source, $directory, $size): string {
            // The first layer can be smaller than the canvas, so seed the composition at the document size.
            $canvas = $size['width'] . 'x' . $size['height'];
            AssetImportTool::run([$magick, '-size', $canvas, 'xc:none', '+size', 'XCF:-',
                '-background', 'none', '-flatten', '-strip', 'PNG32:' . $output], $source, $output, $source);
            $bytes = @file_get_contents($output);
            if ($bytes === false) {
                throw new RuntimeException('Could not read the converted XCF image.');
            }
            return self::store($bytes, $directory, pathinfo($source, PATHINFO_FILENAME));
        });
    }

    public static function store(string $bytes, string $directory, string $name = 'Texture'): string
    {
        $info = @getimagesizefromstring($bytes);
        $extension = match ($info[2] ?? null) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpg',
            default => throw new RuntimeException('Could not read an imported PNG or JPEG texture.'),
        };
        $folder = $directory . DIRECTORY_SEPARATOR . 'Imported Textures';
        if (!is_dir($folder) && !@mkdir($folder) && !is_dir($folder)) {
            throw new RuntimeException('Could not create the Imported Textures folder.');
        }
        $folder = realpath($folder) ?: throw new RuntimeException('Could not locate the Imported Textures folder.');
        $hash = hash('sha256', $bytes);
        $label = trim(substr(preg_replace('/[^a-z0-9_-]+/i', '-', $name), 0, 48), '-_') ?: 'Texture';
        $path = $folder . DIRECTORY_SEPARATOR . $label . '-' . $hash . '.' . $extension;
        if (is_file($path) && @hash_file('sha256', $path) === $hash) {
            return $path;
        }
        $temporary = @tempnam($folder, '.texture-');
        if ($temporary === false) {
            throw new RuntimeException('Could not create the imported texture.');
        }
        try {
            if (dirname($temporary) !== $folder || @file_put_contents($temporary, $bytes) !== strlen($bytes) || !@rename($temporary, $path)) {
                throw new RuntimeException('Could not save the imported texture.');
            }
        } finally {
            @unlink($temporary);
        }
        return $path;
    }
}
