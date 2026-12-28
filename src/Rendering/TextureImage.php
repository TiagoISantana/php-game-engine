<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GL\Buffer\FloatBuffer;
use GL\Texture\Texture2D;
use RuntimeException;
use Throwable;

/** @internal Decodes local material textures and sky panoramas. */
final class TextureImage
{
    public static function load(string $path): Texture2D
    {
        self::requireReadable($path);
        $info = @getimagesize($path);
        if ($info === false || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_BMP, IMAGETYPE_GIF], true)) {
            throw new RuntimeException('Choose a PNG, JPEG, BMP or GIF image.');
        }
        return self::decode($path, $info[0], $info[1]);
    }

    public static function loadSky(string $path): Texture2D
    {
        self::requireReadable($path);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($extension === 'hdr') {
            // Read the Radiance dimensions before asking PHP-GLFW to allocate the pixel buffer.
            $header = @file_get_contents($path, false, null, 0, 65536);
            if ($header === false || preg_match('/\A#\?(?:RADIANCE|RGBE)\r?\n.*?\r?\n\r?\n-Y +([0-9]+) +\+X +([0-9]+)\r?\n/s',
                $header, $dimensions) !== 1) {
                throw new RuntimeException('Could not read the Radiance HDR header.');
            }
            return self::decode($path, (int) $dimensions[2], (int) $dimensions[1], hdr: true);
        }
        $info = @getimagesize($path);
        if (!in_array($extension, ['jpg', 'jpeg'], true) || $info === false || $info[2] !== IMAGETYPE_JPEG) {
            throw new RuntimeException('Choose a Radiance HDR or JPEG image.');
        }
        return self::decode($path, $info[0], $info[1]);
    }

    private static function requireReadable(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Image file could not be opened.');
        }
    }

    private static function decode(string $path, int $width, int $height, bool $hdr = false): Texture2D
    {
        glGetIntegerv(GL_MAX_TEXTURE_SIZE, $limit);
        if ($width < 1 || $height < 1 || $width > $limit || $height > $limit) {
            throw new RuntimeException("Image dimensions must fit within $limit x $limit pixels.");
        }
        $channels = $hdr ? Texture2D::CHANNEL_RGB : Texture2D::CHANNEL_RGBA;
        try {
            $image = Texture2D::fromDisk($path, $channels);
        } catch (Throwable $exception) {
            throw new RuntimeException('Image could not be decoded.', previous: $exception);
        }
        if ($image->width() !== $width || $image->height() !== $height || $image->channels() !== $channels) {
            throw new RuntimeException('Image has an unsupported pixel format.');
        }
        if ($hdr && !($image->buffer() instanceof FloatBuffer)) {
            throw new RuntimeException('HDR skies require PHP-GLFW with floating-point texture support.');
        }
        return $image;
    }
}
