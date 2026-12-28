<?php

declare(strict_types=1);

namespace GameEngine\Project;

use RuntimeException;

/** @internal Creates an ICNS resource from the icon selected for a macOS app. */
final class MacAppIcon
{
    public const FILE_NAME = 'AppIcon.icns';
    // PNG entries for standard and Retina sizes in the ICNS container.
    private const PNG_TYPES = [
        16 => ['icp4'],
        32 => ['icp5', 'ic11'],
        64 => ['icp6', 'ic12'],
        128 => ['ic07'],
        256 => ['ic08', 'ic13'],
        512 => ['ic09', 'ic14'],
        1024 => ['ic10'],
    ];

    public static function check(string $source): void
    {
        self::inspect($source);
    }

    public static function install(string $source, string $destination, string $staging): void
    {
        [$format, $width, $height] = self::inspect($source);
        if ($format === 'icns') {
            if (!@copy($source, $destination)) {
                throw new RuntimeException('Could not copy the app icon into the build.');
            }
            return;
        }

        if ($width !== $height) {
            $side = (string) min($width, $height);
            $square = $staging . '/icon-square.png';
            BuildCommand::run(['/usr/bin/sips', '-s', 'format', 'png', '-c', $side, $side, $source, '--out', $square]);
            $source = $square;
        }

        $entries = '';
        foreach (self::PNG_TYPES as $size => $types) {
            $file = $staging . "/icon-$size.png";
            BuildCommand::run(['/usr/bin/sips', '-s', 'format', 'png', '-z', (string) $size, (string) $size,
                $source, '--out', $file]);
            $png = @file_get_contents($file);
            if ($png === false) {
                throw new RuntimeException('Could not read the resized app icon.');
            }
            foreach ($types as $type) {
                $entries .= $type . pack('N', strlen($png) + 8) . $png;
            }
        }
        $icon = 'icns' . pack('N', strlen($entries) + 8) . $entries;
        if (@file_put_contents($destination, $icon) !== strlen($icon)) {
            throw new RuntimeException('Could not write the app icon into the build.');
        }
    }

    /** @return array{string, int, int} */
    private static function inspect(string $source): array
    {
        if (!is_file($source) || !is_readable($source)) {
            throw new RuntimeException('The selected app icon is missing or unreadable.');
        }
        try {
            $properties = BuildCommand::run(['/usr/bin/sips', '-g', 'format', '-g', 'pixelWidth', '-g', 'pixelHeight', $source]);
        } catch (RuntimeException $error) {
            throw new RuntimeException('Could not read the app icon. Choose an ICNS, PNG, or JPEG file.', previous: $error);
        }
        if (preg_match('/\R[ \t]+format: (icns|png|jpeg)\R[ \t]+pixelWidth: ([1-9]\d*)\R[ \t]+pixelHeight: ([1-9]\d*)\z/',
            $properties, $parts) !== 1) {
            throw new RuntimeException('Choose a valid ICNS, PNG, or JPEG app icon.');
        }
        return [$parts[1], (int) $parts[2], (int) $parts[3]];
    }
}
