<?php

declare(strict_types=1);

namespace GameEngine\Project;

use RuntimeException;

/** @internal Identifies the executable in a supplied Windows or Linux PHP distribution. */
final class PortablePhpRuntime
{
    public static function directory(string $path, ExportPlatform $platform): string
    {
        $directory = realpath($path);
        if ($directory === false || !is_dir($directory)) {
            throw new RuntimeException('Choose the folder containing the ' . $platform->label() . ' PHP runtime.');
        }
        self::architecture($directory, $platform);
        return $directory;
    }

    /** Enable the FFI extension in the staged runtime when the distribution supplies it. */
    public static function enableWindowsFfi(string $directory): void
    {
        $extension = is_file($directory . '/ext/php_ffi.dll') ? './ext/php_ffi.dll' : './php_ffi.dll';
        if (!is_file($directory . '/' . $extension)) {
            return;
        }

        $file = $directory . '/php.ini';
        $ini = is_file($file) ? @file_get_contents($file) : '';
        if ($ini === false) {
            throw new RuntimeException('Could not read the bundled php.ini.');
        }
        // The launcher makes the portable runtime the working directory before starting PHP.
        $bom = str_starts_with($ini, "\xef\xbb\xbf") ? substr($ini, 0, 3) : '';
        $ini = substr($ini, strlen($bom));
        preg_match_all('/^\h*extension\h*=\h*("[^"\r\n]*"|[^;\r\n]*)/mi', $ini, $entries);
        foreach ($entries[1] as $entry) {
            $name = basename(str_replace('\\', '/', trim($entry, " \t\"'")));
            if (in_array(strtolower($name), ['ffi', 'php_ffi.dll'], true)) {
                return;
            }
        }

        $eol = str_contains($ini, "\r\n") ? "\r\n" : "\n";
        $configured = $bom . 'extension="' . $extension . '"' . $eol . $ini;
        if (@file_put_contents($file, $configured) !== strlen($configured)) {
            throw new RuntimeException('Could not enable FFI in the bundled php.ini.');
        }
    }

    public static function architecture(string $directory, ExportPlatform $platform): string
    {
        $file = $directory . ($platform === ExportPlatform::Windows ? '/php.exe' : '/php');
        $handle = @fopen($file, 'rb');
        if ($handle !== false) {
            try {
                $header = fread($handle, 64);
                if (is_string($header) && strlen($header) === 64) {
                    if ($platform === ExportPlatform::Windows && str_starts_with($header, 'MZ')) {
                        $offset = unpack('V', substr($header, 60, 4))[1];
                        if (fseek($handle, $offset) === 0) {
                            $pe = fread($handle, 6);
                            if (is_string($pe) && strlen($pe) === 6 && str_starts_with($pe, "PE\0\0")) {
                                return match (unpack('v', substr($pe, 4, 2))[1]) {
                                    0x8664 => 'x86_64',
                                    0x014c => 'i686',
                                    default => throw new RuntimeException('Use an x64 or x86 Windows PHP runtime.'),
                                };
                            }
                        }
                    } elseif ($platform === ExportPlatform::Linux && str_starts_with($header, "\x7fELF")
                        && in_array(ord($header[4]), [1, 2], true) && in_array(ord($header[5]), [1, 2], true)
                        && in_array(ord($header[7]), [0, 3], true)) {
                        $order = ord($header[5]) === 1 ? 'v' : 'n';
                        $type = unpack($order, substr($header, 16, 2))[1];
                        if (in_array($type, [2, 3], true)) {
                            return match (unpack($order, substr($header, 18, 2))[1]) {
                                62 => 'x86_64', 183 => 'aarch64', 3 => 'i686', 40 => 'arm',
                                default => throw new RuntimeException('This Linux PHP architecture is unsupported.'),
                            };
                        }
                    }
                }
            } finally {
                fclose($handle);
            }
        }
        throw new RuntimeException('The runtime folder needs a native ' . $platform->label() . ' ' . basename($file) . ' executable.');
    }
}
