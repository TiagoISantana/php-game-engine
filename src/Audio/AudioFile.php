<?php

declare(strict_types=1);

namespace GameEngine\Audio;

use GameEngine\Project\AssetPath;
use RuntimeException;

final class AudioFile
{
    public const EXTENSIONS = [
        'wav', 'wave', 'mp3', 'aac', 'acc', 'adts', 'm4a', 'ogg', 'oga', 'opus', 'flac', 'aif', 'aiff', 'aifc', 'caf',
    ];

    public static function formats(): string
    {
        return 'WAV, MP3, AAC, OGG, FLAC or other supported audio';
    }

    public static function supports(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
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
