<?php

declare(strict_types=1);

namespace GameEngine\Audio;

use GameEngine\Scene\Entity;

/** Plays an audio asset without position-dependent attenuation. */
class AudioStreamPlayer extends Entity
{
    public ?string $streamPath = null;
    public string $bus = AudioBuses::MASTER;
    public float $volumeDb = 0.0;
    public float $pitchScale = 1.0;
    public bool $autoplay = false;
    public bool $loop = false;
    private bool $playing = false;
    private bool $autoplayPending = true;
    private int $request = 0;

    public function __construct(string $name = 'AudioStreamPlayer')
    {
        parent::__construct(null, $name);
    }

    public function play(): void
    {
        $this->autoplayPending = false;
        $this->playing = $this->streamPath !== null;
        ++$this->request;
    }

    public function stop(): void
    {
        $this->autoplayPending = $this->playing = false;
    }

    public function isPlaying(): bool
    {
        return $this->playing;
    }

    /** @internal */
    public function startAutoplay(): void
    {
        if ($this->autoplayPending && $this->streamPath !== null) {
            $this->autoplayPending = false;
            if ($this->autoplay) {
                $this->play();
            }
        }
    }

    /** @internal */
    public function playbackRequest(): int
    {
        return $this->request;
    }

    /** @internal */
    public function finish(): void
    {
        $this->playing = false;
        $this->emitSignal('finished');
    }

    /** @internal */
    public function leaveScene(): void
    {
        $this->playing = false;
        $this->autoplayPending = true;
    }

    public function __clone(): void
    {
        parent::__clone();
        $this->leaveScene();
        $this->request = 0;
    }
}
