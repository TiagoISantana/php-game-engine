<?php

declare(strict_types=1);

namespace GameEngine\Project;

use FilesystemIterator;
use RuntimeException;
use UnexpectedValueException;

/** @internal Copies file-manager drops into the open project. */
final class ProjectFileImporter
{
    public static function copy(string $path, string $directory, string $projectDirectory): void
    {
        $source = realpath($path);
        $folder = realpath($directory);
        if ($source === false) {
            throw new RuntimeException('Could not read ' . basename($path) . '.');
        }
        if ($folder === false || !is_dir($folder) || !self::contains($projectDirectory, $folder)) {
            throw new RuntimeException('Choose a folder inside the open project.');
        }
        if (is_dir($source) && self::contains($source, $folder)) {
            throw new RuntimeException('A folder cannot be copied into itself.');
        }
        $name = basename(rtrim($path, DIRECTORY_SEPARATOR));
        if ($name === '' || $name === '.' || $name === '..') {
            $name = basename($source);
        }
        $destination = $folder . DIRECTORY_SEPARATOR . $name;
        $created = [];
        try {
            self::copyEntry($source, $destination, $created);
        } catch (RuntimeException $exception) {
            foreach (array_reverse($created) as [$entry, $isDirectory]) {
                if ($isDirectory) {
                    @rmdir($entry);
                } else {
                    @unlink($entry);
                }
            }
            throw $exception;
        }
    }

    /** @param list<array{string, bool}> $created */
    private static function copyEntry(string $source, string $destination, array &$created): void
    {
        $name = basename($destination);
        if (file_exists($destination) || is_link($destination)) {
            throw new RuntimeException($name . ' already exists.');
        }
        if (is_link($source)) {
            throw new RuntimeException('Copy the linked file or folder directly - ' . $name . '.');
        }
        if (is_dir($source)) {
            if (!@mkdir($destination)) {
                throw new RuntimeException('Could not create ' . $name . '.');
            }
            $created[] = [$destination, true];
            try {
                foreach (new FilesystemIterator($source, FilesystemIterator::SKIP_DOTS) as $entry) {
                    self::copyEntry($entry->getPathname(), $destination . DIRECTORY_SEPARATOR . $entry->getFilename(), $created);
                }
            } catch (UnexpectedValueException $exception) {
                throw new RuntimeException('Could not read folder ' . $name . '.', previous: $exception);
            }
            return;
        }

        $input = is_file($source) ? @fopen($source, 'rb') : false;
        if ($input === false) {
            throw new RuntimeException('Could not read ' . $name . '.');
        }
        try {
            $output = @fopen($destination, 'xb');
            if ($output === false) {
                throw new RuntimeException('Could not create ' . $name . '.');
            }
            $created[] = [$destination, false];
            try {
                $size = fstat($input)['size'] ?? false;
                $copied = @stream_copy_to_stream($input, $output);
                if ($copied === false || ($size !== false && $size !== $copied) || !@fflush($output)) {
                    throw new RuntimeException('Could not copy all of ' . $name . '.');
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }
    }

    public static function contains(string $directory, string $path): bool
    {
        return $path === $directory || str_starts_with($path, rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }
}
