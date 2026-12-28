<?php

declare(strict_types=1);

namespace GameEngine\Audio;

use RuntimeException;

/** Decoded mono or stereo samples ready for the playback device. */
final class PcmSound
{
    public function __construct(public readonly string $bytes, public readonly int $rate, public readonly int $channels, public readonly int $bits)
    {
        if ($bytes === '' || $rate <= 0 || $rate > 2147483647 || !in_array($channels, [1, 2], true) || !in_array($bits, [8, 16], true)
            || strlen($bytes) > 2147483647 || strlen($bytes) % ($channels * intdiv($bits, 8)) !== 0) {
            throw new RuntimeException('Audio needs complete mono or stereo PCM samples.');
        }
    }

    public static function load(string $path, bool $spatial): self
    {
        if (PHP_OS_FAMILY === 'Darwin') {
            return CoreAudioDecoder::load($path, $spatial);
        }
        $sound = self::wave($path);
        return $spatial && $sound->channels === 2 ? $sound->mono() : $sound;
    }

    private static function wave(string $path): self
    {
        $data = @file_get_contents($path);
        if ($data === false || strlen($data) < 12 || substr($data, 0, 4) !== 'RIFF' || substr($data, 8, 4) !== 'WAVE') {
            throw new RuntimeException('Invalid WAV file.');
        }
        $length = 8 + unpack('V', $data, 4)[1];
        if ($length > strlen($data)) {
            throw new RuntimeException('Incomplete WAV file.');
        }
        $format = $samples = null;
        for ($offset = 12; $offset + 8 <= $length;) {
            $name = substr($data, $offset, 4);
            $size = unpack('V', $data, $offset + 4)[1];
            $offset += 8;
            if ($size > $length - $offset) {
                throw new RuntimeException('Incomplete WAV chunk.');
            }
            if ($name === 'fmt ' && $size >= 16) {
                $format = unpack('vkind/vchannels/Vrate/VbyteRate/valignment/vbits', $data, $offset);
            } elseif ($name === 'data' && $samples === null) {
                $samples = substr($data, $offset, $size);
            }
            $offset += $size + ($size % 2);
        }
        if ($samples === null || ($format['kind'] ?? null) !== 1 || !in_array($format['bits'], [8, 16], true)
            || $format['alignment'] !== $format['channels'] * intdiv($format['bits'], 8)) {
            throw new RuntimeException('Use an uncompressed 8-bit or 16-bit PCM WAV.');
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
