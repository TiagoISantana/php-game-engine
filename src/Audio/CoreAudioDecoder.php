<?php

declare(strict_types=1);

namespace GameEngine\Audio;

use FFI;
use RuntimeException;
use Throwable;

/** @internal Decodes the platform's audio formats to interleaved PCM on macOS. */
final class CoreAudioDecoder
{
    private const TOOLBOX = '/System/Library/Frameworks/AudioToolbox.framework/AudioToolbox';
    private const FOUNDATION = '/System/Library/Frameworks/CoreFoundation.framework/CoreFoundation';
    private const BUFFER_FRAMES = 4096;
    private const FILE_FORMAT = 0x66666d74;
    private const CLIENT_FORMAT = 0x63666d74;
    private const LINEAR_PCM = 0x6c70636d;
    private const SIGNED_PACKED_PCM = 12;

    private static ?FFI $toolbox = null;
    private static ?FFI $foundation = null;

    public static function load(string $path, bool $spatial): PcmSound
    {
        try {
            $api = self::$toolbox ??= FFI::cdef(<<<'C'
                typedef struct {
                    double mSampleRate;
                    uint32_t mFormatID, mFormatFlags, mBytesPerPacket, mFramesPerPacket;
                    uint32_t mBytesPerFrame, mChannelsPerFrame, mBitsPerChannel, mReserved;
                } AudioStreamBasicDescription;
                typedef struct { uint32_t mNumberChannels, mDataByteSize; void *mData; } AudioBuffer;
                typedef struct { uint32_t mNumberBuffers; AudioBuffer mBuffers[1]; } AudioBufferList;
                int32_t ExtAudioFileOpenURL(const void *, void **);
                int32_t ExtAudioFileGetProperty(void *, uint32_t, uint32_t *, void *);
                int32_t ExtAudioFileSetProperty(void *, uint32_t, uint32_t, const void *);
                int32_t ExtAudioFileRead(void *, uint32_t *, AudioBufferList *);
                int32_t ExtAudioFileDispose(void *);
                C, self::TOOLBOX);
            $cf = self::$foundation ??= FFI::cdef(<<<'C'
                const void *CFURLCreateFromFileSystemRepresentation(const void *, const char *, long, unsigned char);
                void CFRelease(const void *);
                C, self::FOUNDATION);
        } catch (Throwable $error) {
            throw new RuntimeException('PHP FFI and Core Audio are required to decode audio on macOS.', previous: $error);
        }

        $url = $cf->CFURLCreateFromFileSystemRepresentation(null, $path, strlen($path), 0);
        if ($url === null || FFI::isNull($url)) {
            throw new RuntimeException('Could not open the audio file.');
        }
        $file = $api->new('void *');
        try {
            self::check($api->ExtAudioFileOpenURL($url, FFI::addr($file)), 'Could not decode audio file');
            return self::read($api, $file, $spatial);
        } finally {
            if (!FFI::isNull($file)) {
                $api->ExtAudioFileDispose($file);
            }
            $cf->CFRelease($url);
        }
    }

    private static function read(FFI $api, FFI\CData $file, bool $spatial): PcmSound
    {
        $source = $api->new('AudioStreamBasicDescription');
        $size = $api->new('uint32_t');
        $size->cdata = FFI::sizeof($source);
        self::check($api->ExtAudioFileGetProperty($file, self::FILE_FORMAT, FFI::addr($size), FFI::addr($source)), 'Could not read audio format');
        $channels = $source->mChannelsPerFrame;
        $rate = $source->mSampleRate;
        if (!in_array($channels, [1, 2], true) || !is_finite($rate) || $rate < 1.0 || $rate > 2147483647) {
            throw new RuntimeException('Use mono or stereo audio with a valid sample rate.');
        }
        $outputChannels = $spatial ? 1 : $channels;
        $frameSize = $outputChannels * 2;
        $client = $api->new('AudioStreamBasicDescription');
        $client->mSampleRate = $rate;
        $client->mFormatID = self::LINEAR_PCM;
        $client->mFormatFlags = self::SIGNED_PACKED_PCM;
        $client->mBytesPerPacket = $client->mBytesPerFrame = $frameSize;
        $client->mFramesPerPacket = 1;
        $client->mChannelsPerFrame = $outputChannels;
        $client->mBitsPerChannel = 16;
        self::check($api->ExtAudioFileSetProperty($file, self::CLIENT_FORMAT, FFI::sizeof($client), FFI::addr($client)), 'Could not convert audio to PCM');

        $capacity = $frameSize * self::BUFFER_FRAMES;
        $data = $api->new('char[' . $capacity . ']');
        $pcm = $api->new('AudioBufferList');
        $pcm->mNumberBuffers = 1;
        $pcm->mBuffers[0]->mNumberChannels = $outputChannels;
        $pcm->mBuffers[0]->mData = FFI::addr($data[0]);
        $frames = $api->new('uint32_t');
        $samples = '';
        do {
            $frames->cdata = self::BUFFER_FRAMES;
            $pcm->mBuffers[0]->mDataByteSize = $capacity;
            self::check($api->ExtAudioFileRead($file, FFI::addr($frames), FFI::addr($pcm)), 'Could not read audio samples');
            $samples .= FFI::string(FFI::addr($data[0]), $frames->cdata * $frameSize);
        } while ($frames->cdata > 0);
        return new PcmSound($samples, (int) round($rate), $outputChannels, 16);
    }

    private static function check(int $status, string $action): void
    {
        if ($status !== 0) {
            throw new RuntimeException($action . ' (Core Audio ' . $status . ').');
        }
    }
}
