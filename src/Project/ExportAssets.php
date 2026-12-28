<?php

declare(strict_types=1);

namespace GameEngine\Project;

use RuntimeException;

/** @internal Finds project files named by gameplay scripts or the export manifest. */
final class ExportAssets
{
    public const MANIFEST = 'export-assets.json';

    /** @var array<string, string> Paths relative to the export and their source files. */
    private array $files = [];
    /** @var array<string, true> */
    private array $scanned = [];

    public function __construct(private readonly string $project)
    {
    }

    public function readManifest(): void
    {
        $path = $this->project . '/' . self::MANIFEST;
        if (!is_file($path)) {
            return;
        }
        $source = @file_get_contents($path);
        $entries = $source === false ? null : json_decode($source);
        if (!is_array($entries)) {
            throw new RuntimeException(self::MANIFEST . ' must list project-relative files or folders.');
        }
        foreach ($entries as $entry) {
            if (!is_string($entry) || $entry === '' || str_contains($entry, "\0")
                || preg_match('~^(?:[/\\\\]|[a-z]:)~i', $entry) === 1) {
                throw new RuntimeException(self::MANIFEST . ' must list project-relative files or folders.');
            }
            $relative = $this->relativePath($this->project . '/' . $entry);
            if ($relative === null || $relative === self::MANIFEST) {
                throw new RuntimeException('Invalid path in ' . self::MANIFEST . ' - ' . $entry . '.');
            }
            $file = $this->project . '/' . $relative;
            if (!is_file($file) && !is_dir($file)) {
                throw new RuntimeException('Missing export asset - ' . $entry . '.');
            }
            $this->files[$relative] = $file;
            $this->scanFile($file);
        }
    }

    /** @return array<string, string> */
    public function files(): array
    {
        return $this->files;
    }

    /** Preserves the authored path for project files reached through a symlink. */
    public function relativePath(string $path): ?string
    {
        $path = str_replace('/', DIRECTORY_SEPARATOR, $path);
        $relative = AssetPath::forProject($path, $this->project);
        if ($relative === $path) {
            return null;
        }
        $parts = [];
        foreach (explode('/', $relative) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
            } else {
                $parts[] = $part;
            }
        }
        if ($parts === [] || in_array($parts[0], [Project::PLAYER_DATA_DIRECTORY, self::MANIFEST, 'project.json'], true)) {
            return null;
        }
        return implode('/', $parts);
    }

    public function scanFile(string $path): void
    {
        if (!self::isPhp($path) || isset($this->scanned[$path]) || !is_file($path)) {
            return;
        }
        $this->scanned[$path] = true;
        $source = @file_get_contents($path);
        if ($source === false) {
            throw new RuntimeException('Could not read project script - ' . basename($path) . '.');
        }
        $this->scanScript($source, dirname($path));
    }

    public function scanScript(string $source, ?string $directory = null): void
    {
        $directory ??= $this->project;
        foreach (token_get_all($source) as $token) {
            if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $literal = $token[1];
            $contents = substr($literal, 1, -1);
            $path = $literal[0] === "'" ? strtr($contents, ["\\\\" => "\\", "\\'" => "'"]) : stripcslashes($contents);
            if ($path === '' || str_contains($path, "\0") || str_contains($path, "\n")
                || (pathinfo($path, PATHINFO_EXTENSION) === '' && !str_contains($path, '/'))) {
                continue;
            }
            // __DIR__ concatenations usually spell their suffix with a leading slash.
            $candidates = str_starts_with($path, '/')
                ? [$path, $directory . $path, $this->project . $path]
                : [$this->project . '/' . $path, $directory . '/' . $path];
            foreach ($candidates as $candidate) {
                $relative = $this->relativePath($candidate);
                if ($relative === null || !is_file($file = $this->project . '/' . $relative)) {
                    continue;
                }
                $this->files[$relative] = $file;
                $this->scanFile($file);
                break;
            }
        }
    }

    public static function isPhp(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['php', 'phtml', 'inc', 'php3', 'php4', 'php5', 'php7', 'php8'], true);
    }

    public static function isMedia(string $extension): bool
    {
        return in_array($extension, [
            'png', 'jpg', 'jpeg', 'gif', 'bmp', 'tga', 'hdr', 'exr', 'dds', 'ktx', 'ktx2', 'webp', 'svg', 'psd', 'xcf', 'ico', 'icns',
            'wav', 'wave', 'mp3', 'ogg', 'oga', 'opus', 'm4a', 'aac', 'adts', 'aif', 'aiff', 'aifc', 'caf', 'flac',
            'mp4', 'mov', 'avi', 'mkv', 'webm', 'obj', 'mtl', 'dae', 'fbx', 'blend', 'gltf', 'glb', 'stl', 'ply', '3ds',
            'ttf', 'otf', 'woff', 'woff2',
        ], true);
    }
}
