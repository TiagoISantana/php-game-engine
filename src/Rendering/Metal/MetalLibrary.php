<?php

declare(strict_types=1);

namespace GameEngine\Rendering\Metal;

use GameEngine\EngineSettings;
use GameEngine\Project\BuildCommand;
use Phar;
use RuntimeException;

/** @internal Compiles the bridge for development or packages it with a macOS build. */
final class MetalLibrary
{
    public const FILE_NAME = 'metal-renderer.dylib';

    public static function path(): string
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            throw new RuntimeException('Metal is available on macOS.');
        }
        $archive = class_exists(Phar::class) ? Phar::running(false) : '';
        if ($archive !== '') {
            $library = dirname($archive) . '/' . self::FILE_NAME;
            if (!is_file($library)) {
                throw new RuntimeException('This app does not contain the Metal bridge.');
            }
            return $library;
        }

        $directory = (EngineSettings::directory() ?? sys_get_temp_dir() . '/php-game-engine') . '/Metal';
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the Metal build cache.');
        }
        $version = hash('sha256', php_uname('m') . file_get_contents(__FILE__)
            . file_get_contents(__DIR__ . '/Bridge.h') . file_get_contents(__DIR__ . '/Bridge.m'));
        $library = $directory . '/' . $version . '-' . self::FILE_NAME;
        if (!is_file($library)) {
            $temporary = @tempnam($directory, '.metal-');
            if ($temporary === false) {
                throw new RuntimeException('Could not open the Metal build cache.');
            }
            try {
                self::build($temporary);
                if (!@rename($temporary, $library)) {
                    throw new RuntimeException('Could not publish the Metal bridge.');
                }
            } finally {
                @unlink($temporary);
            }
        }
        return $library;
    }

    public static function build(string $destination): void
    {
        BuildCommand::run(['/usr/bin/xcrun', '--sdk', 'macosx', 'clang', '-arch', php_uname('m'),
            '-mmacosx-version-min=11.0', '-dynamiclib', '-fobjc-arc', '-O2', '-DGL_SILENCE_DEPRECATION',
            '-install_name', '@loader_path/' . self::FILE_NAME,
            '-framework', 'Foundation', '-framework', 'Metal', '-framework', 'IOSurface',
            '-framework', 'OpenGL', __DIR__ . '/Bridge.m', '-o', $destination]);
        BuildCommand::run(['/usr/bin/codesign', '--force', '--sign', '-', $destination]);
    }
}
