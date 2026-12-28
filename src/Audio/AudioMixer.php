<?php

declare(strict_types=1);

namespace GameEngine\Audio;

use GameEngine\Input;
use GameEngine\Scene\Scene;
use GL\Math\Vec3;
use GL\Math\Vec4;
use RuntimeException;

/** @internal Updates the audio players belonging to the active game scene. */
final class AudioMixer
{
    private ?OpenAlDevice $device = null;
    private ?Scene $scene = null;
    private bool $paused = false;
    private ?string $error = null;
    /** @var array<int, array{node: AudioStreamPlayer, path: string, key: string, source: int, request: int}> */
    private array $voices = [];
    /** @var array<string, array{buffer: int, references: int}> */
    private array $buffers = [];

    public function __construct(private readonly string $directory, private readonly AudioBuses $buses)
    {
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function update(Scene $scene, Input $input): void
    {
        if ($this->scene !== $scene) {
            $this->leaveScene();
            $this->scene = $scene;
        }
        $this->device?->activate();
        foreach ($this->voices as $id => $voice) {
            $player = $voice['node'];
            if (!$scene->contains($player)) {
                $player->leaveScene();
                $this->drop($id);
            } elseif (!$player->isPlaying() || $player->streamPath !== $voice['path']) {
                $this->drop($id);
            }
        }

        $listener = $bounds = $gains = null;
        foreach ($scene->entities() as $player) {
            if ($this->scene !== $scene) {
                break;
            }
            if (!$player instanceof AudioStreamPlayer || !$scene->contains($player)) {
                continue;
            }
            $player->startAutoplay();
            if (!$player->isPlaying()) {
                continue;
            }
            if ($player->streamPath === null) {
                $player->stop();
                continue;
            }
            $id = spl_object_id($player);
            try {
                $this->device ??= new OpenAlDevice();
                $voice = $this->voices[$id] ?? $this->createVoice($player);
                $restart = $voice['request'] !== $player->playbackRequest();
                $state = $this->device->state($voice['source']);
                $finished = !$restart && $state === OpenAlDevice::STOPPED;
                if ($finished) {
                    $this->drop($id);
                } else {
                    $listener ??= $this->updateListener($scene);
                    if ($player instanceof AudioStreamPlayer2D) {
                        $bounds ??= $input->viewportSize();
                    }
                    $gains ??= $this->buses->gains();
                    $gain = $gains[$player->bus] ?? $gains[AudioBuses::MASTER];
                    $this->configureVoice($voice['source'], $player, $listener, $bounds, $gain);
                    if ($restart) {
                        $this->device->rewind($voice['source']);
                        $this->voices[$id]['request'] = $player->playbackRequest();
                    }
                    if (!$this->paused && ($restart || $state === OpenAlDevice::INITIAL)) {
                        $this->device->play($voice['source']);
                    }
                }
            } catch (RuntimeException $error) {
                $this->error = $player->name . ' - ' . $error->getMessage();
                $player->stop();
                $this->drop($id);
                continue;
            }
            if ($finished) {
                $player->finish();
            }
        }
    }

    private function createVoice(AudioStreamPlayer $player): array
    {
        $file = AudioFile::existing($player->streamPath, $this->directory);
        $spatial = $player instanceof AudioStreamPlayer2D || $player instanceof AudioStreamPlayer3D;
        $key = ($spatial ? 'mono:' : 'direct:') . $file;
        $buffer = $this->buffers[$key]['buffer'] ?? null;
        $newBuffer = $buffer === null;
        $buffer ??= $this->device->buffer(PcmSound::load($file, $spatial));
        try {
            $source = $this->device->source($buffer);
        } catch (RuntimeException $error) {
            if ($newBuffer) {
                $this->device->deleteBuffer($buffer);
            }
            throw $error;
        }
        $this->buffers[$key] ??= ['buffer' => $buffer, 'references' => 0];
        ++$this->buffers[$key]['references'];
        return $this->voices[spl_object_id($player)] = [
            'node' => $player, 'path' => $player->streamPath, 'key' => $key, 'source' => $source, 'request' => $player->playbackRequest(),
        ];
    }

    private function configureVoice(int $source, AudioStreamPlayer $player, Vec3 $listener, ?array $viewport, float $busGain): void
    {
        $relative = true;
        $position = new Vec3(0.0, 0.0, 0.0);
        $level = is_finite($player->volumeDb) ? max(AudioBuses::MIN_DB, min(AudioBuses::MAX_DB, $player->volumeDb)) : AudioBuses::MIN_DB;
        $gain = AudioBuses::gain($level) * $busGain;
        if ($player instanceof AudioStreamPlayer3D) {
            $relative = false;
            $position = $player->worldPosition();
            $distance = Vec3::distance($position, $listener);
            $unit = max(0.01, $player->unitSize);
            $gain *= ($unit / max($unit, $distance)) * self::rangeGain($distance, $player->maxDistance);
        } elseif ($player instanceof AudioStreamPlayer2D) {
            [$width, $height] = $viewport;
            $world = $player->worldPosition();
            $dx = $world->x - $width * 0.5;
            $dy = $world->y - $height * 0.5;
            $pan = max(-1.0, min(1.0, $dx / max(1.0, $width * 0.5)));
            $position = new Vec3($pan, 0.0, -sqrt(1.0 - $pan * $pan));
            $gain *= self::rangeGain(hypot($dx, $dy), $player->maxDistance);
        }
        $pitch = is_finite($player->pitchScale) ? max(0.25, min(4.0, $player->pitchScale)) : 1.0;
        $gain = is_nan($gain) ? 0.0 : min(16.0, $gain);
        $this->device->configure($source, $position, $gain, $pitch, $relative, $player->loop);
    }

    private static function rangeGain(float $distance, float $limit): float
    {
        return $limit > 0.0 ? max(0.0, 1.0 - $distance / $limit) : 1.0;
    }

    private function updateListener(Scene $scene): Vec3
    {
        $camera = $scene->activeCamera();
        $position = $camera?->worldPosition() ?? $scene->cameraPosition;
        $up = new Vec3(0, 1, 0);
        if ($camera !== null) {
            $forward = $camera->forwardDirection();
            $rotation = $camera->worldRotationMatrix();
            $axis = $rotation * new Vec4(0, 1, 0, 0);
            $up = new Vec3($axis->x, $axis->y, $axis->z);
        } else {
            $direction = $scene->cameraTarget - $position;
            $forward = $direction->length() > 0.0 ? Vec3::normalized($direction) : new Vec3(0, 0, -1);
            if (abs($forward->y) > 0.999) {
                $up = new Vec3(0, 0, 1);
            }
        }
        $this->device->listener($position, $forward, $up);
        return $position;
    }

    public function setPaused(bool $paused): void
    {
        if ($this->paused === $paused) {
            return;
        }
        $this->paused = $paused;
        $this->device?->activate();
        foreach ($this->voices as ['source' => $source]) {
            $state = $this->device->state($source);
            if ($paused && $state === OpenAlDevice::PLAYING) {
                $this->device->pause($source);
            } elseif (!$paused && $state === OpenAlDevice::PAUSED) {
                $this->device->play($source);
            }
        }
    }

    public function leaveScene(): void
    {
        $this->device?->activate();
        foreach (array_keys($this->voices) as $id) {
            $this->drop($id);
        }
        foreach ($this->scene?->entities() ?? [] as $node) {
            if ($node instanceof AudioStreamPlayer) {
                $node->leaveScene();
            }
        }
        $this->scene = null;
        $this->error = null;
    }

    public function close(): void
    {
        $this->device?->close();
        $this->device = null;
        $this->voices = $this->buffers = [];
        foreach ($this->scene?->entities() ?? [] as $node) {
            if ($node instanceof AudioStreamPlayer) {
                $node->leaveScene();
            }
        }
        $this->scene = null;
    }

    private function drop(int $id): void
    {
        if (!isset($this->voices[$id])) {
            return;
        }
        ['key' => $key, 'source' => $source] = $this->voices[$id];
        unset($this->voices[$id]);
        $this->device->deleteSource($source);
        if (--$this->buffers[$key]['references'] === 0) {
            $this->device->deleteBuffer($this->buffers[$key]['buffer']);
            unset($this->buffers[$key]);
        }
    }
}
