<?php

declare(strict_types=1);

namespace GameEngine\Gameplay;

use GameEngine\Animation\AnimationPlayer;
use GameEngine\Animation\AnimationTree;
use GameEngine\Animation\TweenEase;
use GameEngine\Audio\AudioStreamPlayer;
use GameEngine\Project\ProjectRuntime;
use GameEngine\Scene\Camera;
use GameEngine\Scene\CanvasLayer;
use GameEngine\Scene\Entity;
use GameEngine\Scene\Light3D;
use GameEngine\Scene\RigidBody3D;
use GameEngine\Scene\SceneInstance3D;
use GameEngine\Scene\Skeleton3D;
use GL\Math\Vec3;
use InvalidArgumentException;

/** An authored event and its action, reusable across instances of the same scene. */
final class VisualRule
{
    public const EVENTS = [
        'enter' => 'On Scene Entry or Spawn',
        'frame' => 'Each Frame',
        'input' => 'Input Action Pressed',
        'signal' => 'On Node Signal',
        'timer' => 'Repeat on a Timer',
    ];
    public const CONTINUOUS_ACTIONS = ['move', 'rotate', 'light', 'velocity', 'blend', 'retarget'];

    /** Label, target class, and the additional value's editor type. */
    public const ACTIONS = [
        'move' => ['Move by Offset', Entity::class, 'vector'],
        'rotate' => ['Rotate by Degrees', Entity::class, 'vector'],
        'move-to' => ['Set or Tween Position', Entity::class, 'tween'],
        'rotate-to' => ['Set or Tween Rotation', Entity::class, 'tween'],
        'scale-to' => ['Set or Tween Scale', Entity::class, 'tween'],
        'light' => ['Set Light Energy', Light3D::class, 'number'],
        'toggle-light' => ['Toggle Light Energy', Light3D::class, 'number'],
        'velocity' => ['Set Linear Velocity', RigidBody3D::class, 'vector'],
        'camera' => ['Activate Camera', Camera::class, null],
        'show' => ['Show Overlay', CanvasLayer::class, null],
        'hide' => ['Hide Overlay', CanvasLayer::class, null],
        'play-audio' => ['Play Audio', AudioStreamPlayer::class, null],
        'stop-audio' => ['Stop Audio', AudioStreamPlayer::class, null],
        'play-clip' => ['Play Animation Clip', AnimationPlayer::class, 'clip'],
        'stop-clip' => ['Stop Animation Clip', AnimationPlayer::class, null],
        'tree-event' => ['Trigger AnimationTree Event', AnimationTree::class, 'text'],
        'tree-state' => ['Travel to AnimationTree State', AnimationTree::class, 'state'],
        'blend' => ['Set Animation Blend Position', AnimationTree::class, 'number'],
        'retarget' => ['Retarget Rotations from Skeleton', Skeleton3D::class, 'bones'],
        'emit' => ['Emit Signal on Node', Entity::class, 'text'],
        'group' => ['Emit Signal to Group', null, 'group'],
        'switch' => ['Switch Scene', null, 'scene'],
        'spawn' => ['Instance Scene under this Node', null, 'scene'],
        'message' => ['Show Viewport Message', null, 'text'],
    ];

    public function __construct(
        public readonly string $event,
        public readonly string $when,
        public readonly string $action,
        public readonly ?string $target,
        public readonly string $value = '',
        public readonly float $duration = 0.0,
        public readonly TweenEase $ease = TweenEase::Linear,
        public readonly ?string $signalFilter = null,
    ) {
        if (!isset(self::EVENTS[$event], self::ACTIONS[$action])) {
            throw new InvalidArgumentException('Choose a known event and action.');
        }
        [, $targetType, $format] = self::ACTIONS[$action];
        if ($targetType !== null && trim($target ?? '') === '') {
            throw new InvalidArgumentException('Choose a target node.');
        }
        if (in_array($event, ['input', 'signal'], true) && trim($when) === '') {
            throw new InvalidArgumentException('Enter the input action or signal name.');
        }
        if ($event === 'timer' && self::number($when) <= 0.0) {
            throw new InvalidArgumentException('Choose a positive timer interval.');
        }
        if ($event === 'frame' && !in_array($action, self::CONTINUOUS_ACTIONS, true)) {
            throw new InvalidArgumentException('Choose a continuous action for Each Frame.');
        }
        if (!is_finite($duration) || $duration < 0.0) {
            throw new InvalidArgumentException('Choose a nonnegative duration.');
        }
        match ($format) {
            'number' => self::number($value),
            'vector', 'tween' => self::vector($value),
            'group' => self::groupSignal($value),
            'bones' => self::boneMap($value),
            'text', 'clip', 'state', 'scene' => trim($value) !== ''
                ?: throw new InvalidArgumentException('Enter an action value.'),
            default => null,
        };
        if (in_array($action, ['light', 'toggle-light'], true) && (float) $value < 0.0) {
            throw new InvalidArgumentException('Light energy must be nonnegative.');
        }
    }

    public function record(): array
    {
        return ['event' => $this->event, 'when' => $this->when, 'action' => $this->action, 'target' => $this->target,
            'value' => $this->value, 'duration' => $this->duration, 'ease' => $this->ease->name, 'signalFilter' => $this->signalFilter];
    }

    public static function fromRecord(mixed $record): self
    {
        if (!is_array($record) || !is_string($record['event'] ?? null) || !is_string($record['action'] ?? null)
            || !is_string($record['when'] ?? '') || !is_string($record['value'] ?? '')
            || (isset($record['target']) && !is_string($record['target']))
            || (isset($record['signalFilter']) && !is_string($record['signalFilter']))
            || (!is_int($record['duration'] ?? 0) && !is_float($record['duration'] ?? 0))
            || !is_string($record['ease'] ?? 'Linear')) {
            throw new InvalidArgumentException('Invalid visual event record.');
        }
        $eases = array_column(TweenEase::cases(), null, 'name');
        return new self($record['event'], $record['when'] ?? '', $record['action'], $record['target'] ?? null,
            $record['value'] ?? '', (float) ($record['duration'] ?? 0),
            $eases[$record['ease'] ?? 'Linear'] ?? throw new InvalidArgumentException('Unknown tween easing.'), $record['signalFilter'] ?? null);
    }

    /** @internal Run the authored action using the same APIs as PHP gameplay scripts. */
    public function run(ProjectRuntime $game, Entity $owner, float $dt): void
    {
        $scene = $game->scene();
        [, $type] = self::ACTIONS[$this->action];
        $node = $type === null ? null : $scene->findNode($this->target, $owner);
        if ($type !== null && !$node instanceof $type) {
            throw new InvalidArgumentException('Target is missing or incompatible - ' . $this->target);
        }
        if (in_array($this->action, ['move-to', 'rotate-to', 'scale-to'], true)) {
            $this->transform($game, $node);
            return;
        }
        $step = $this->event === 'frame' ? $dt : 1.0;
        match ($this->action) {
            'move' => $game->applyVisualTransform($node, 'position', $node->position + self::vector($this->value) * $step),
            'rotate' => $game->applyVisualTransform($node, 'rotation', $node->rotation + self::vector($this->value) * deg2rad($step)),
            'light' => $node->energy = (float) $this->value,
            'toggle-light' => $node->energy = $node->energy > 0.0 ? 0.0 : (float) $this->value,
            'velocity' => $node->linearVelocity = self::vector($this->value),
            'camera' => $scene->setActiveCamera($node),
            'show' => $node->visible = true,
            'hide' => $node->visible = false,
            'play-audio' => $node->play(),
            'stop-audio', 'stop-clip' => $node->stop(),
            'play-clip' => $node->play($this->value),
            'tree-event' => $node->trigger($this->value),
            'tree-state' => $node->travel($this->value),
            'blend' => $node->blendPosition = (float) $this->value,
            'retarget' => $this->retarget($game, $owner, $node),
            'emit' => $node->emitSignal($this->value),
            'group' => $scene->emitToGroup(...self::groupSignal($this->value)),
            'switch' => $game->switchScene($this->value),
            'spawn' => $this->spawn($game, $owner),
            'message' => $scene->status = $this->value,
        };
    }

    private function transform(ProjectRuntime $game, Entity $target): void
    {
        $property = match ($this->action) {
            'rotate-to' => 'rotation',
            'scale-to' => 'scale',
            default => 'position',
        };
        $value = self::vector($this->value);
        if ($property === 'rotation') {
            $value = $value * deg2rad(1.0);
        }
        $game->applyVisualTransform($target, $property, $value, $this->duration, $this->ease);
    }

    private function retarget(ProjectRuntime $game, Entity $owner, Skeleton3D $source): void
    {
        if (!$owner instanceof Skeleton3D || $owner === $source) {
            throw new InvalidArgumentException('Choose a different source skeleton.');
        }
        $owner->retarget($game->scene(), $source, self::boneMap($this->value));
    }

    private function spawn(ProjectRuntime $game, Entity $owner): void
    {
        for ($parent = $owner; $parent !== null; $parent = $parent->parent()) {
            if ($parent instanceof SceneInstance3D && $parent->sourceScene === $this->value) {
                throw new InvalidArgumentException('Cannot spawn a scene inside an instance of itself.');
            }
        }
        $base = trim(str_replace('/', ' ', $this->value));
        if ($base === '' || $base === '.' || $base === '..') {
            $base = 'Scene Instance';
        }
        $name = $base;
        for ($number = 2; $game->scene()->findNode($name, $owner) !== null; ++$number) {
            $name = $base . ' ' . $number;
        }
        $game->instantiateScene($this->value, $name, $owner);
    }

    private static function number(string $value): float
    {
        if (!is_numeric($value) || !is_finite((float) $value) || abs((float) $value) > 3.4e38) {
            throw new InvalidArgumentException('Enter a finite number.');
        }
        return (float) $value;
    }

    public static function vector(string $value): Vec3
    {
        $parts = preg_split('/[\s,]+/', trim($value));
        if (count($parts) !== 3) {
            throw new InvalidArgumentException('Enter three values for X, Y and Z.');
        }
        return new Vec3(...array_map(self::number(...), $parts));
    }

    /** @return array{string, string} */
    private static function groupSignal(string $value): array
    {
        $parts = array_map(trim(...), explode(',', $value, 2));
        if (count($parts) !== 2 || in_array('', $parts, true)) {
            throw new InvalidArgumentException('Enter a group and signal separated by a comma.');
        }
        return $parts;
    }

    /** @return array<string, string> */
    private static function boneMap(string $value): array
    {
        $map = [];
        foreach (trim($value) === '' ? [] : explode(',', $value) as $pair) {
            $names = array_map(trim(...), explode('=', $pair, 2));
            if (count($names) !== 2 || in_array('', $names, true)) {
                throw new InvalidArgumentException('Use Source=Target pairs separated by commas.');
            }
            $map[$names[0]] = $names[1];
        }
        return $map;
    }
}
