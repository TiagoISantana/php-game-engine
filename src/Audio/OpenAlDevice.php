<?php

declare(strict_types=1);

namespace GameEngine\Audio;

use FFI;
use GL\Math\Vec3;
use RuntimeException;
use Throwable;

/** @internal Owns native playback resources in one OpenAL context. */
final class OpenAlDevice
{
    public const INITIAL = 0x1011;
    public const PLAYING = 0x1012;
    public const PAUSED = 0x1013;
    public const STOPPED = 0x1014;
    private const SOURCE_RELATIVE = 0x202;
    private const PITCH = 0x1003;
    private const POSITION = 0x1004;
    private const LOOPING = 0x1007;
    private const BUFFER = 0x1009;
    private const GAIN = 0x100a;
    private const ORIENTATION = 0x100f;
    private const SOURCE_STATE = 0x1010;

    private readonly FFI $api;
    private ?FFI\CData $device = null;
    private ?FFI\CData $context = null;

    public function __construct()
    {
        if (!class_exists(FFI::class, false)) {
            throw new RuntimeException(PHP_OS_FAMILY === 'Windows'
                ? 'PHP FFI is unavailable. Check php_ffi.dll and its dependencies in the PHP runtime.'
                : 'Enable the PHP FFI extension in php.ini (extension=ffi).');
        }
        if (in_array(strtolower((string) ini_get('ffi.enable')), ['', '0', 'off', 'false', 'no', 'none'], true)) {
            throw new RuntimeException('Set ffi.enable=1 in php.ini for audio.');
        }
        $libraries = match (PHP_OS_FAMILY) {
            'Darwin' => ['/System/Library/Frameworks/OpenAL.framework/OpenAL'],
            'Windows' => [dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'OpenAL32.dll', 'OpenAL32.dll'],
            default => ['libopenal.so.1', 'libopenal.so'],
        };
        $definition = <<<'C'
            void *alcOpenDevice(const char *);
            signed char alcCloseDevice(void *);
            void *alcCreateContext(void *, const int *);
            signed char alcMakeContextCurrent(void *);
            void *alcGetCurrentContext(void);
            void alcDestroyContext(void *);
            int alGetError(void);
            void alDistanceModel(int);
            void alGenBuffers(int, unsigned int *);
            void alDeleteBuffers(int, const unsigned int *);
            void alBufferData(unsigned int, int, const char *, int, int);
            void alGenSources(int, unsigned int *);
            void alDeleteSources(int, const unsigned int *);
            void alSourcei(unsigned int, int, int);
            void alSourcef(unsigned int, int, float);
            void alSource3f(unsigned int, int, float, float, float);
            void alGetSourcei(unsigned int, int, int *);
            void alSourcePlay(unsigned int);
            void alSourcePause(unsigned int);
            void alSourceRewind(unsigned int);
            void alListener3f(int, float, float, float);
            void alListenerfv(int, const float *);
            C;
        $api = $loadError = null;
        foreach ($libraries as $library) {
            try {
                $api = FFI::cdef($definition, $library);
                break;
            } catch (Throwable $error) {
                $loadError = $error;
            }
        }
        $this->api = $api ?? throw new RuntimeException(PHP_OS_FAMILY === 'Windows'
            ? 'Could not load OpenAL32.dll. Place a DLL matching PHP beside php.exe.'
            : 'Could not load the OpenAL audio library.', previous: $loadError);
        try {
            $this->device = $api->alcOpenDevice(null);
            if ($this->device === null || FFI::isNull($this->device)) {
                $this->device = null;
                throw new RuntimeException('No audio output device is available.');
            }
            $this->context = $api->alcCreateContext($this->device, null);
            if ($this->context === null || FFI::isNull($this->context)) {
                $this->context = null;
                throw new RuntimeException('Could not create an OpenAL playback context.');
            }
            $this->activate();
            $api->alDistanceModel(0);
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    public function activate(): void
    {
        if ($this->api->alcGetCurrentContext() != $this->context && !$this->api->alcMakeContextCurrent($this->context)) {
            throw new RuntimeException('Could not activate audio output.');
        }
    }

    public function buffer(PcmSound $sound): int
    {
        $format = 0x1100 + ($sound->channels === 2 ? 2 : 0) + ($sound->bits === 16 ? 1 : 0);
        $id = $this->api->new('unsigned int');
        $this->api->alGenBuffers(1, FFI::addr($id));
        $this->check('Could not allocate audio buffer');
        $this->api->alBufferData($id->cdata, $format, $sound->bytes, strlen($sound->bytes), $sound->rate);
        try {
            $this->check('Could not upload audio samples');
        } catch (RuntimeException $error) {
            $this->deleteBuffer($id->cdata);
            throw $error;
        }
        return $id->cdata;
    }

    public function source(int $buffer): int
    {
        $id = $this->api->new('unsigned int');
        $this->api->alGenSources(1, FFI::addr($id));
        $this->check('Could not allocate audio player');
        $this->api->alSourcei($id->cdata, self::BUFFER, $buffer);
        try {
            $this->check('Could not bind audio stream');
        } catch (RuntimeException $error) {
            $this->deleteSource($id->cdata);
            throw $error;
        }
        return $id->cdata;
    }

    public function configure(int $source, Vec3 $position, float $gain, float $pitch, bool $relative, bool $loop): void
    {
        $this->api->alSourcei($source, self::SOURCE_RELATIVE, (int) $relative);
        $this->api->alSource3f($source, self::POSITION, $position->x, $position->y, $position->z);
        $this->api->alSourcef($source, self::GAIN, $gain);
        $this->api->alSourcef($source, self::PITCH, $pitch);
        $this->api->alSourcei($source, self::LOOPING, (int) $loop);
        $this->check('Could not update audio player');
    }

    public function listener(Vec3 $position, Vec3 $forward, Vec3 $up): void
    {
        $orientation = $this->api->new('float[6]');
        foreach ([$forward->x, $forward->y, $forward->z, $up->x, $up->y, $up->z] as $i => $value) {
            $orientation[$i] = $value;
        }
        $this->api->alListener3f(self::POSITION, $position->x, $position->y, $position->z);
        $this->api->alListenerfv(self::ORIENTATION, $orientation);
        $this->check('Could not update audio listener');
    }

    public function state(int $source): int
    {
        $state = $this->api->new('int');
        $this->api->alGetSourcei($source, self::SOURCE_STATE, FFI::addr($state));
        return $state->cdata;
    }

    public function play(int $source): void
    {
        $this->api->alSourcePlay($source);
        $this->check('Could not play audio stream');
    }

    public function pause(int $source): void
    {
        $this->api->alSourcePause($source);
    }

    public function rewind(int $source): void
    {
        $this->api->alSourceRewind($source);
    }

    public function deleteSource(int $source): void
    {
        $id = $this->api->new('unsigned int');
        $id->cdata = $source;
        $this->api->alDeleteSources(1, FFI::addr($id));
    }

    public function deleteBuffer(int $buffer): void
    {
        $id = $this->api->new('unsigned int');
        $id->cdata = $buffer;
        $this->api->alDeleteBuffers(1, FFI::addr($id));
    }

    private function check(string $action): void
    {
        if (($error = $this->api->alGetError()) !== 0) {
            throw new RuntimeException(sprintf('%s (OpenAL 0x%x).', $action, $error));
        }
    }

    public function close(): void
    {
        if ($this->context !== null) {
            if ($this->api->alcGetCurrentContext() == $this->context) {
                $this->api->alcMakeContextCurrent(null);
            }
            $this->api->alcDestroyContext($this->context);
            $this->context = null;
        }
        if ($this->device !== null) {
            $this->api->alcCloseDevice($this->device);
            $this->device = null;
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
