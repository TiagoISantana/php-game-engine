<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use GameEngine\Animation\AnimationPlayer;
use GameEngine\Audio\AudioStreamPlayer;

enum AreaTriggerAction: string
{
    case Message = 'message';
    case Signal = 'signal';
    case PlayAudio = 'play_audio';
    case StopAudio = 'stop_audio';
    case PlayAnimation = 'play_animation';

    public function label(): string
    {
        return match ($this) {
            self::Message => 'Show Message',
            self::Signal => 'Emit Node Signal',
            self::PlayAudio => 'Play Audio',
            self::StopAudio => 'Stop Audio',
            self::PlayAnimation => 'Play Animation',
        };
    }

    public function acceptsTarget(Entity $node): bool
    {
        return match ($this) {
            self::Message => false,
            self::Signal => true,
            self::PlayAudio, self::StopAudio => $node instanceof AudioStreamPlayer,
            self::PlayAnimation => $node instanceof AnimationPlayer,
        };
    }
}
