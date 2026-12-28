<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use GameEngine\Animation\AnimationPlayer;
use GameEngine\Audio\AudioStreamPlayer;
use InvalidArgumentException;

/** A saved action for an Area3D overlap event. */
final class AreaTriggerConnection
{
    public function __construct(
        public readonly string $event,
        public readonly AreaTriggerAction $action,
        public readonly ?string $target = null,
        public readonly ?string $argument = null,
    ) {
        if (!in_array($event, [Area3D::BODY_ENTERED, Area3D::BODY_EXITED], true)) {
            throw new InvalidArgumentException('Unknown Area3D event.');
        }
        $needsTarget = $action !== AreaTriggerAction::Message;
        $needsArgument = in_array($action, [AreaTriggerAction::Message, AreaTriggerAction::Signal, AreaTriggerAction::PlayAnimation], true);
        if ($needsTarget !== ($target !== null) || ($target !== null && (trim($target) === '' || str_contains($target, "\0")))) {
            throw new InvalidArgumentException('This trigger action needs a valid target path.');
        }
        if ($needsArgument !== ($argument !== null) || ($argument !== null && trim($argument) === '')) {
            throw new InvalidArgumentException('This trigger action needs a value.');
        }
    }

    /** @return array{event: string, action: string, target?: string, argument?: string} */
    public function record(): array
    {
        $record = ['event' => $this->event, 'action' => $this->action->value];
        if ($this->target !== null) {
            $record['target'] = $this->target;
        }
        if ($this->argument !== null) {
            $record['argument'] = $this->argument;
        }
        return $record;
    }

    public static function fromRecord(mixed $record): self
    {
        if (!is_array($record) || !is_string($record['event'] ?? null) || !is_string($record['action'] ?? null)
            || (isset($record['target']) && !is_string($record['target'])) || (isset($record['argument']) && !is_string($record['argument']))) {
            throw new InvalidArgumentException('Invalid Area3D connection.');
        }
        $action = AreaTriggerAction::tryFrom($record['action']) ?? throw new InvalidArgumentException('Unknown Area3D action.');
        return new self($record['event'], $action, $record['target'] ?? null, $record['argument'] ?? null);
    }

    /** @internal Runs a connection in the scene containing the source area. */
    public function dispatch(Scene $scene, Area3D $area, PhysicsBody3D $body): void
    {
        if ($this->action === AreaTriggerAction::Message) {
            $scene->status = $this->argument;
            return;
        }
        $target = $scene->findNode($this->target, $area);
        if ($target === null) {
            return;
        }
        if ($this->action === AreaTriggerAction::Signal) {
            $target->emitSignal($this->argument, $body, $area);
        } elseif ($target instanceof AudioStreamPlayer) {
            match ($this->action) {
                AreaTriggerAction::PlayAudio => $target->play(),
                AreaTriggerAction::StopAudio => $target->stop(),
                default => null,
            };
        } elseif ($target instanceof AnimationPlayer && $this->action === AreaTriggerAction::PlayAnimation) {
            try {
                $target->play($this->argument);
            } catch (InvalidArgumentException) {
                // A clip can be removed or renamed after the connection was authored.
            }
        }
    }
}
