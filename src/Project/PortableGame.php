<?php

declare(strict_types=1);

namespace GameEngine\Project;

use PharData;
use RecursiveIteratorIterator;
use RuntimeException;

/** @internal Opens the portable game's writable copy and installs its Linux desktop entry on request. */
final class PortableGame
{
    /** @return array{string, string}|null A project path and title, or null after installing a desktop entry. */
    public static function open(string $bin, bool $installDesktop): ?array
    {
        $source = @file_get_contents($bin . '/build.json');
        $config = $source === false ? null : json_decode($source, true);
        if (!is_array($config) || !is_string($config['project'] ?? null) || !is_string($config['title'] ?? null)
            || !is_string($config['id'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/', $config['id']) !== 1) {
            throw new RuntimeException('The packaged game information is missing or invalid.');
        }
        $platform = ExportPlatform::host();
        if (($config['platform'] ?? null) !== $platform->value || $platform === ExportPlatform::MacOS) {
            throw new RuntimeException('Run this build on its target operating system.');
        }
        $platform->checkFileName($config['project']);
        $platform->checkFileName($config['title']);
        $data = self::dataDirectory($platform);
        if ($installDesktop && $platform === ExportPlatform::Linux) {
            self::installDesktop($bin, $data, $config['title'], $config['id']);
            return null;
        }
        if (!extension_loaded('glfw') || !class_exists(\GL\Math\Vec3::class)) {
            throw new RuntimeException('The bundled PHP runtime needs PHP-GLFW. Check bin/runtime/php.ini.');
        }
        $profiles = $data . '/PHP Game Engine/Builds';
        $profile = $profiles . '/' . $config['id'];
        $project = $profile . '/' . $config['project'];
        if (!is_file($project . '/project.json')) {
            self::makeDirectory($profiles);
            $staging = $profiles . '/.unpack-' . bin2hex(random_bytes(12));
            self::makeDirectory($staging);
            try {
                self::extractGame($bin . '/game.zip', $staging, $platform);
                if (!is_file($staging . '/' . $config['project'] . '/project.json')
                    || (!@rename($staging, $profile) && !is_file($project . '/project.json'))) {
                    throw new RuntimeException('Could not prepare the packaged game.');
                }
            } finally {
                if (is_dir($staging)) {
                    self::removeDirectory($staging);
                }
            }
        }
        if (!@chdir($project)) {
            throw new RuntimeException('Could not open the game data directory.');
        }
        return [$project, $config['title']];
    }

    private static function extractGame(string $path, string $destination, ExportPlatform $platform): void
    {
        $archive = new PharData($path);
        $archive->extractTo($destination);
        // Phar can leave explicit empty ZIP directories out of the extracted copy.
        $files = new RecursiveIteratorIterator($archive, RecursiveIteratorIterator::SELF_FIRST);
        foreach ($files as $file) {
            if (!$file->isDir()) {
                continue;
            }
            $relative = $files->getSubIterator()->getSubPathname();
            if ($platform === ExportPlatform::Windows) {
                $relative = str_replace('\\', '/', $relative);
            }
            foreach (explode('/', $relative) as $name) {
                $platform->checkFileName($name);
            }
            self::makeDirectory($destination . '/' . $relative);
        }
    }

    private static function dataDirectory(ExportPlatform $platform): string
    {
        if ($platform === ExportPlatform::Windows) {
            $data = getenv('LOCALAPPDATA');
            if ($data === false || $data === '') {
                throw new RuntimeException('Windows did not provide a local app data directory.');
            }
            return $data;
        }
        $data = getenv('XDG_DATA_HOME');
        if (is_string($data) && str_starts_with($data, '/')) {
            return $data;
        }
        $home = getenv('HOME');
        if (!is_string($home) || !str_starts_with($home, '/')) {
            throw new RuntimeException('Could not locate your home directory.');
        }
        return $home . '/.local/share';
    }

    private static function installDesktop(string $bin, string $data, string $title, string $buildId): void
    {
        $launcher = dirname($bin) . '/Play';
        $command = '"' . strtr(str_replace('%', '%%', $launcher), ['\\' => '\\\\', '"' => '\\"', '$' => '\\$', '`' => '\\`']) . '"';
        $icon = is_file($bin . '/AppIcon.png') ? $bin . '/AppIcon.png' : 'applications-games';
        $desktop = "[Desktop Entry]\nType=Application\nName=" . self::desktopValue($title)
            . "\nExec=" . self::desktopValue($command) . "\nIcon=" . self::desktopValue($icon)
            . "\nTerminal=false\nCategories=Game;\n";
        $applications = $data . '/applications';
        self::makeDirectory($applications);
        $file = $applications . '/php-game-engine-' . $buildId . '.desktop';
        $temporary = @tempnam($applications, '.desktop-');
        if ($temporary === false) {
            throw new RuntimeException('Could not prepare the desktop entry.');
        }
        try {
            if (@file_put_contents($temporary, $desktop) !== strlen($desktop)
                || !@chmod($temporary, 0644) || !@rename($temporary, $file)) {
                throw new RuntimeException('Could not install the desktop entry.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
        echo $file, PHP_EOL;
    }

    private static function desktopValue(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']);
    }

    private static function makeDirectory(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException('Could not create ' . $path . '.');
        }
    }

    private static function removeDirectory(string $directory): void
    {
        foreach (@scandir($directory) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $directory . '/' . $name;
            if (is_dir($path) && !is_link($path)) {
                self::removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($directory);
    }
}
