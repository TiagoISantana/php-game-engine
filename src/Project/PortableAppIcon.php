<?php

declare(strict_types=1);

namespace GameEngine\Project;

use RuntimeException;

/** @internal Reads artwork and prepares an ICO or PNG resource for a portable build. */
final class PortableAppIcon
{
    public static function check(string $path, ExportPlatform $target): int
    {
        $type = is_file($path) && is_readable($path) ? (@getimagesize($path)[2] ?? null) : null;
        if ($type === IMAGETYPE_PNG || $type === IMAGETYPE_JPEG || ($type === IMAGETYPE_ICO && $target === ExportPlatform::Windows)) {
            return $type;
        }
        throw new RuntimeException($target === ExportPlatform::Windows
            ? 'Choose a readable ICO, PNG, or JPEG icon.' : 'Choose a readable PNG or JPEG icon.');
    }

    public static function install(string $source, string $destination, ExportPlatform $target): void
    {
        $type = self::check($source, $target);
        if ($type === IMAGETYPE_ICO || ($type === IMAGETYPE_PNG && $target === ExportPlatform::Linux)) {
            if (!@copy($source, $destination)) {
                throw new RuntimeException('Could not copy the app icon.');
            }
            return;
        }
        if (!extension_loaded('gd')) {
            throw new RuntimeException('Enable PHP GD to convert the icon, or choose a native icon file.');
        }
        $image = $type === IMAGETYPE_PNG ? @imagecreatefrompng($source) : @imagecreatefromjpeg($source);
        if ($image === false) {
            throw new RuntimeException('Could not decode the selected app icon.');
        }
        $size = $target === ExportPlatform::Windows ? 256 : 512;
        $square = imagecreatetruecolor($size, $size);
        imagealphablending($square, false);
        imagesavealpha($square, true);
        $side = min(imagesx($image), imagesy($image));
        imagecopyresampled($square, $image, 0, 0, intdiv(imagesx($image) - $side, 2),
            intdiv(imagesy($image) - $side, 2), $size, $size, $side, $side);
        if ($target === ExportPlatform::Linux) {
            if (!imagepng($square, $destination)) {
                throw new RuntimeException('Could not write the Linux app icon.');
            }
            return;
        }

        ob_start();
        try {
            $encoded = imagepng($square);
            $png = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$encoded || !is_string($png) || $png === '') {
            throw new RuntimeException('Could not encode the Windows app icon.');
        }
        // An ICO directory entry uses zero for a 256-pixel width and height.
        $icon = pack('vvvCCCCvvVV', 0, 1, 1, 0, 0, 0, 0, 1, 32, strlen($png), 22) . $png;
        if (@file_put_contents($destination, $icon) !== strlen($icon)) {
            throw new RuntimeException('Could not write the Windows app icon.');
        }
    }
}
