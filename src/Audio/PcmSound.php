<?php

declare(strict_types=1);

namespace GameEngine\Audio;

use RuntimeException;

/** Decoded mono or stereo samples ready for the playback device. */
final class PcmSound
{
    private const PCM_SUBFORMAT = "\x01\x00\x00\x00\x00\x00\x10\x00\x80\x00\x00\xaa\x00\x38\x9b\x71";

    public function __construct(public readonly string $bytes, public readonly int $rate, public readonly int $channels, public readonly int $bits)
    {
        if ($bytes === '' || $rate <= 0 || $rate > 2147483647 || !in_array($channels, [1, 2], true) || !in_array($bits, [8, 16], true)
            || strlen($bytes) > 2147483647 || strlen($bytes) % ($channels * intdiv($bits, 8)) !== 0) {
            throw new RuntimeException('Audio needs complete mono or stereo PCM samples.');
        }
    }

    /** Decode a local audio file. Spatial playback uses one channel for panning. */
    public static function load(string $path, bool $spatial = false): self
    {
        $file = realpath($path);
        if ($file === false || !is_file($file) || !is_readable($file)) {
            throw new RuntimeException('Could not read the audio file.');
        }
        try {
            if (PHP_OS_FAMILY === 'Darwin') {
                return CoreAudioDecoder::load($file, $spatial);
            }
            $sound = self::fromWaveFile($file);
            return $spatial ? $sound->mono() : $sound;
        } catch (RuntimeException $error) {
            return FfmpegAudioDecoder::load($file, $spatial, $error);
        }
    }

    /** @internal Read PCM WAV directly, including the WAV file produced by FFmpeg. */
    public static function fromWaveFile(string $path): self
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw new RuntimeException('Could not read the WAV file.');
        }
        try {
            return self::readWave($file);
        } finally {
            fclose($file);
        }
    }

    /** @param resource $file */
    private static function readWave($file): self
    {
        $header = fread($file, 12);
        if ($header === false || strlen($header) !== 12 || substr($header, 0, 4) !== 'RIFF' || substr($header, 8, 4) !== 'WAVE') {
            throw new RuntimeException('Invalid WAV file.');
        }
        $length = 8 + unpack('V', $header, 4)[1];
        if ($length < 12 || $length > (fstat($file)['size'] ?? 0)) {
            throw new RuntimeException('Incomplete WAV file.');
        }
        $format = $sampleOffset = $sampleSize = null;
        for ($offset = 12; $offset + 8 <= $length;) {
            $chunk = fread($file, 8);
            if ($chunk === false || strlen($chunk) !== 8) {
                throw new RuntimeException('Incomplete WAV chunk.');
            }
            $name = substr($chunk, 0, 4);
            $size = unpack('V', $chunk, 4)[1];
            $offset += 8;
            if ($size > $length - $offset) {
                throw new RuntimeException('Incomplete WAV chunk.');
            }
            if ($name === 'fmt ' && $size >= 16) {
                $data = fread($file, min($size, 40));
                if ($data === false || strlen($data) !== min($size, 40)) {
                    throw new RuntimeException('Incomplete WAV format.');
                }
                $format = unpack('vkind/vchannels/Vrate/VbyteRate/valignment/vbits', $data);
                if ($format['kind'] === 0xfffe && $size >= 40 && unpack('v', $data, 16)[1] >= 22
                    && unpack('v', $data, 18)[1] === $format['bits'] && substr($data, 24, 16) === self::PCM_SUBFORMAT) {
                    $format['kind'] = 1;
                }
            } elseif ($name === 'data' && $sampleOffset === null) {
                $sampleOffset = $offset;
                $sampleSize = $size;
            }
            $offset += $size + ($size % 2);
            if (fseek($file, $offset) !== 0) {
                throw new RuntimeException('Could not read WAV chunks.');
            }
        }
        if ($sampleOffset === null || ($format['kind'] ?? null) !== 1 || !in_array($format['bits'], [8, 16], true)
            || $format['alignment'] !== $format['channels'] * intdiv($format['bits'], 8)) {
            throw new RuntimeException('Use an uncompressed 8-bit or 16-bit PCM WAV.');
        }
        if ($sampleSize > 2147483647) {
            throw new RuntimeException('Audio is too large for a playback buffer.');
        }
        if (fseek($file, $sampleOffset) !== 0) {
            throw new RuntimeException('Could not read WAV samples.');
        }
        $samples = $sampleSize > 0 ? stream_get_contents($file, $sampleSize) : '';
        if ($samples === false || strlen($samples) !== $sampleSize) {
            throw new RuntimeException('Incomplete WAV samples.');
        }
        if ($format['bits'] === 16 && pack('S', 1) !== pack('v', 1)) {
            for ($i = 0, $end = strlen($samples) - 1; $i < $end; $i += 2) {
                [$samples[$i], $samples[$i + 1]] = [$samples[$i + 1], $samples[$i]];
            }
        }
        return new self($samples, $format['rate'], $format['channels'], $format['bits']);
    }

    /** @internal Converts stereo samples for spatial playback on backends that need mono. */
    public function mono(): self
    {
        $mono = '';
        $length = strlen($this->bytes);
        if ($this->channels === 1) {
            return $this;
        }
        if ($this->bits === 8) {
            for ($i = 0; $i < $length; $i += 2) {
                $mono .= chr(intdiv(ord($this->bytes[$i]) + ord($this->bytes[$i + 1]), 2));
            }
        } else {
            for ($i = 0; $i < $length; $i += 4) {
                [$left, $right] = array_values(unpack('s2', $this->bytes, $i));
                $mono .= pack('s', intdiv($left + $right, 2));
            }
        }
        return new self($mono, $this->rate, 1, $this->bits);
    }
}
