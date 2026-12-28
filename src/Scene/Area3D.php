<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use InvalidArgumentException;

/** A trigger volume that reports solid bodies entering and leaving its box. */
final class Area3D extends CollisionObject3D
{
    public const BODY_ENTERED = 'body_entered';
    public const BODY_EXITED = 'body_exited';

    /** @var array<int, PhysicsBody3D> */
    private array $overlapping = [];
    /** @var list<AreaTriggerConnection> */
    private array $triggerConnections = [];

    public function __construct(string $name = 'Area3D')
    {
        parent::__construct(null, $name);
    }

    /** @param callable(PhysicsBody3D): void $listener */
    public function onBodyEntered(callable $listener): void
    {
        $this->connect(self::BODY_ENTERED, $listener);
    }

    /** @param callable(PhysicsBody3D): void $listener */
    public function onBodyExited(callable $listener): void
    {
        $this->connect(self::BODY_EXITED, $listener);
    }

    /** @return list<AreaTriggerConnection> */
    public function triggerConnections(): array
    {
        return $this->triggerConnections;
    }

    /** @param list<AreaTriggerConnection> $connections */
    public function setTriggerConnections(array $connections): void
    {
        foreach ($connections as $connection) {
            if (!$connection instanceof AreaTriggerConnection) {
                throw new InvalidArgumentException('Expected an Area3D trigger connection.');
            }
        }
        $this->triggerConnections = array_values($connections);
    }

    /** @return list<PhysicsBody3D> */
    public function overlappingBodies(): array
    {
        return array_values($this->overlapping);
    }

    /** @internal @param array<int, PhysicsBody3D> $bodies Keyed by object ID. */
    public function updateOverlaps(array $bodies): void
    {
        $entered = array_diff_key($bodies, $this->overlapping);
        $exited = array_diff_key($this->overlapping, $bodies);
        $this->overlapping = $bodies;
        foreach ($exited as $body) {
            $this->notifyOverlap(self::BODY_EXITED, $body);
        }
        foreach ($entered as $body) {
            $this->notifyOverlap(self::BODY_ENTERED, $body);
        }
    }

    private function notifyOverlap(string $event, PhysicsBody3D $body): void
    {
        $scene = $this->attachedScene();
        $this->emitSignal($event, $body);
        if ($scene === null) {
            return;
        }
        foreach ($this->triggerConnections as $connection) {
            if ($this->attachedScene() !== $scene) {
                break;
            }
            if ($connection->event === $event) {
                $connection->dispatch($scene, $this, $body);
            }
        }
    }

    public function __clone(): void
    {
        parent::__clone();
        $this->overlapping = [];
    }
}
