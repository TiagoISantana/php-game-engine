<?php

declare(strict_types=1);

namespace GameEngine\Audio;

use RuntimeException;

/** @internal Decodes audio that the local PCM or Core Audio reader cannot open. */
final class FfmpegAudioDecoder
{
    public static function load(string $path, bool $spatial, RuntimeException $nativeError): PcmSound
    {
        if (!function_exists('proc_open')) {
            throw new RuntimeException($nativeError->getMessage() . ' FFmpeg decoding requires proc_open.', previous: $nativeError);
        }
        $executable = self::executable();
        if ($executable === null) {
            throw new RuntimeException($nativeError->getMessage() . ' Install FFmpeg on PATH or beside PHP for additional audio formats.',
                previous: $nativeError);
        }
        $output = @tempnam(sys_get_temp_dir(), 'php-game-audio-');
        if ($output === false) {
            throw new RuntimeException('Could not create a temporary audio file.');
        }
        try {
            $command = [
                $executable, '-nostdin', '-hide_banner', '-loglevel', 'error', '-xerror', '-y',
                '-protocol_whitelist', 'file', '-format_whitelist', 'aac,aiff,caf,flac,loas,mov,mp3,ogg,w64,wav',
                '-i', $path, '-map', '0:a:0', '-ac', $spatial ? '1' : '2', '-c:a', 'pcm_s16le', '-f', 'wav', $output,
            ];
            $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $process = @proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['pipe', 'w']],
                $pipes, options: ['bypass_shell' => true]);
            if ($process === false) {
                throw new RuntimeException('Could not start FFmpeg for audio decoding.');
            }
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                $detail = strtok(trim($errors ?: ''), "\r\n");
                throw new RuntimeException('FFmpeg could not decode ' . basename($path) . '.' . ($detail ? ' ' . $detail : ''),
                    previous: $nativeError);
            }
            return PcmSound::fromWaveFile($output);
        } finally {
            @unlink($output);
        }
    }

    private static function executable(): ?string
    {
        $program = PHP_OS_FAMILY === 'Windows' ? 'ffmpeg.exe' : 'ffmpeg';
        $directories = [dirname(PHP_BINARY), ...explode(PATH_SEPARATOR, getenv('PATH') ?: '')];
        if (PHP_OS_FAMILY === 'Darwin') {
            array_push($directories, '/opt/homebrew/bin', '/usr/local/bin');
        }
        foreach ($directories as $directory) {
            $directory = trim($directory, '"');
            if ($directory !== '') {
                $path = realpath($directory . DIRECTORY_SEPARATOR . $program);
                if ($path !== false && is_file($path) && is_executable($path)) {
                    return $path;
                }
            }
        }
        return null;
    }
}
