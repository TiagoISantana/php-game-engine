<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use RuntimeException;

/** @internal Opens the macOS file picker and returns the selected path. */
final class MacFilePicker
{
    private const OSASCRIPT = '/usr/bin/osascript';

    public static function isAvailable(): bool
    {
        return PHP_OS_FAMILY === 'Darwin' && function_exists('proc_open') && is_executable(self::OSASCRIPT);
    }

    public static function choose(string $prompt, ?string $directory = null, ?string $fileType = null): ?string
    {
        return self::chooseItem('file', $prompt, $directory, $fileType);
    }

    public static function chooseFolder(string $prompt, ?string $directory = null): ?string
    {
        return self::chooseItem('folder', $prompt, $directory);
    }

    private static function chooseItem(string $item, string $prompt, ?string $directory, ?string $fileType = null): ?string
    {
        $arguments = [$prompt];
        $chooser = 'choose ' . $item . ' with prompt (item 1 of argv)';
        if ($directory !== null && is_dir($directory)) {
            $arguments[] = $directory;
            $chooser .= ' default location ((POSIX file (item ' . count($arguments) . ' of argv)) as alias)';
        }
        if ($fileType !== null) {
            $arguments[] = $fileType;
            $chooser .= ' of type {item ' . count($arguments) . ' of argv}';
        }
        $script = <<<APPLESCRIPT
            on run argv
                try
                    return POSIX path of ($chooser)
                on error number -128
                    return ""
                end try
            end run
            APPLESCRIPT;

        $process = @proc_open([self::OSASCRIPT, '-e', $script, '--', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('File picker unavailable.');
        }

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || $output === false) {
            throw new RuntimeException('File picker unavailable.');
        }

        // Strip the output terminator while preserving whitespace in the selected path.
        $path = str_ends_with($output, "\n") ? substr($output, 0, -1) : $output;

        return $path === '' ? null : $path;
    }
}
