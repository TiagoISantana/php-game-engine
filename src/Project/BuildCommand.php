<?php

declare(strict_types=1);

namespace GameEngine\Project;

use RuntimeException;

/** @internal Runs a tool used to assemble a game build. */
final class BuildCommand
{
    /** @param list<string> $command */
    public static function run(array $command): string
    {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('Export Build needs PHP process execution.');
        }
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @proc_open($command, [0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes,
            options: ['bypass_shell' => true]);
        if ($process === false) {
            throw new RuntimeException('Could not run ' . basename($command[0]) . ' while creating the build.');
        }
        $output = trim(stream_get_contents($pipes[1]) ?: '');
        fclose($pipes[1]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException(basename($command[0]) . ' failed.' . ($output === '' ? '' : ' ' . $output));
        }
        return $output;
    }
}
