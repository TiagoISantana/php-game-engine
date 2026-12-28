<?php

declare(strict_types=1);

namespace GameEngine\Project;

use RuntimeException;

/** Resolves external assets and keeps paths inside a project portable. */
final class AssetPath
{
    public static function absolute(string $path, string $directory): string
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new RuntimeException('Invalid asset path.');
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = str_replace('/', '\\', $path);
            $absolute = str_starts_with($path, '\\')
                || (preg_match('/^[a-z]:/i', $path) === 1 && ($path[2] ?? '') === '\\');
        } else {
            $absolute = str_starts_with($path, '/');
        }
        return $absolute ? $path : rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $path;
    }

    public static function forProject(string $absolute, string $directory): string
    {
        $prefix = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return str_starts_with($absolute, $prefix)
            ? str_replace(DIRECTORY_SEPARATOR, '/', substr($absolute, strlen($prefix))) : $absolute;
    }
}
