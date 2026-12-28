<?php

declare(strict_types=1);

namespace GameEngine\Project;

use RuntimeException;

/** @internal Converts node script paths between project records and local files. */
final class NodeScriptPath
{
    public static function absolute(string $path, string $directory): string
    {
        if (str_contains($path, "\0") || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'php') {
            throw new RuntimeException('Choose a .php script file.');
        }
        return AssetPath::absolute($path, $directory);
    }

    public static function existing(string $path, string $directory): string
    {
        $absolute = self::absolute($path, $directory);
        $file = realpath($absolute);
        if ($file === false || !is_file($file) || !is_readable($file)) {
            throw new RuntimeException('Cannot read script file.');
        }

        return self::absolute($file, $directory);
    }

    public static function forProject(string $path, string $directory): string
    {
        $absolute = self::absolute($path, $directory);
        return AssetPath::forProject($absolute, $directory);
    }
}
