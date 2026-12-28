<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use RuntimeException;

/** @internal Runs asset converters with temporary output. */
final class AssetImportTool
{
    /** @param list<string> $locations */
    public static function find(string $name, array $locations = []): ?string
    {
        $program = $name . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        foreach (explode(PATH_SEPARATOR, getenv('PATH') ?: '') as $directory) {
            $directory = trim($directory, '"');
            if ($directory !== '') {
                $locations[] = $directory . DIRECTORY_SEPARATOR . $program;
            }
        }
        foreach ($locations as $candidate) {
            $path = realpath($candidate);
            if ($path !== false && is_file($path) && is_executable($path)) {
                return $path;
            }
        }
        return null;
    }

    /** @param Closure(string): mixed $use */
    public static function withOutput(string $name, Closure $use): mixed
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'php-game-asset-' . bin2hex(random_bytes(8));
        if (!@mkdir($directory, 0700)) {
            throw new RuntimeException('Could not create a temporary asset import folder.');
        }
        $output = $directory . DIRECTORY_SEPARATOR . $name;
        try {
            return $use($output);
        } finally {
            @unlink($output);
            @rmdir($directory);
        }
    }

    /** @param list<string> $command */
    public static function run(array $command, string $source, string $target, ?string $input = null): void
    {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('Asset conversion needs PHP process execution.');
        }
        $tool = basename($command[0]);
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @proc_open($command, [0 => ['file', $input ?? $null, 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes,
            cwd: dirname($source), options: ['bypass_shell' => true]);
        if ($process === false) {
            throw new RuntimeException('Could not start ' . $tool . '.');
        }
        $output = stream_get_contents($pipes[1]) ?: '';
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || !is_file($target)) {
            $detail = preg_match('/\b(?:ERROR|RuntimeError):[ \t]*([^\r\n]+)/i', $output, $matches) === 1
                ? ' ' . trim($matches[1]) : '';
            throw new RuntimeException($tool . ' could not convert ' . basename($source) . '.' . $detail);
        }
    }
}
