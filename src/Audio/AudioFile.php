<?php

declare(strict_types=1);

namespace GameEngine\Audio;

use GameEngine\Project\AssetPath;
use RuntimeException;

final class AudioFile
{
    public static function formats(): string
    {
        return PHP_OS_FAMILY === 'Darwin' ? 'WAV, MP3, OGG, M4A or other system audio' : '8-bit or 16-bit PCM WAV';
    }

    public static function supports(string $path): bool
    {
        $formats = PHP_OS_FAMILY === 'Darwin'
            ? ['wav', 'wave', 'mp3', 'ogg', 'oga', 'opus', 'm4a', 'aac', 'adts', 'aif', 'aiff', 'aifc', 'caf', 'flac'] : ['wav', 'wave'];
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), $formats, true);
    }

    public static function existing(string $path, string $directory): string
    {
        $file = realpath(AssetPath::absolute($path, $directory));
        if ($file === false || !is_file($file) || !is_readable($file)) {
            throw new RuntimeException('Could not read the audio file.');
        }
        if (!self::supports($path)) {
            throw new RuntimeException('Choose ' . self::formats() . '.');
        }
        return $file;
    }
}
