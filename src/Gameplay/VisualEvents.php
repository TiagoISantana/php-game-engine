<?php

declare(strict_types=1);

namespace GameEngine\Gameplay;

use Closure;
use GameEngine\Input;
use GameEngine\Project\ProjectRuntime;
use GameEngine\Scene\Entity;
use GameEngine\Scene\Scene;
use InvalidArgumentException;
use RuntimeException;

/** @internal Runs visual rules with their own scene and instance state. */
final class VisualEvents
{
    /** @var list<array{Entity, VisualRule}> */
    private array $pending = [];
    /** @var array<int, array{Entity, VisualRule, float}> */
    private array $updates = [];
    /** @var array<int, array{Entity, string, Closure}> */
    private array $listeners = [];
    private int $activation = 0;

    public function enter(Scene $scene): void
    {
        foreach ($this->listeners as [$node, $signal, $listener]) {
            $node->disconnect($signal, $listener);
        }
        $this->pending = $this->updates = $this->listeners = [];
        ++$this->activation;
        $this->bind($scene->entities());
    }

    /** @param iterable<Entity> $nodes */
    public function bind(iterable $nodes): void
    {
        foreach ($nodes as $node) {
            foreach ($node->visualRules() as $rule) {
                if ($rule->event === 'enter') {
                    $this->pending[] = [$node, $rule];
                } elseif ($rule->event === 'signal') {
                    $listener = $node->connect($rule->when, function (mixed ...$data) use ($node, $rule): void {
                        if ($rule->signalFilter === null || ($data[0] ?? null) === $rule->signalFilter) {
                            $this->pending[] = [$node, $rule];
                        }
                    });
                    $this->listeners[] = [$node, $rule->when, $listener];
                } else {
                    $this->updates[] = [$node, $rule, 0.0];
                }
            }
        }
    }

    public function advance(ProjectRuntime $game, Input $input, float $dt): void
    {
        $scene = $game->scene();
        foreach ($this->listeners as $index => [$node, $signal, $listener]) {
            if (!$scene->contains($node)) {
                $node->disconnect($signal, $listener);
                unset($this->listeners[$index]);
            }
        }
        foreach ($this->updates as $index => [$node, $rule, $elapsed]) {
            if (!$scene->contains($node)) {
                unset($this->updates[$index]);
                continue;
            }
            if ($rule->event === 'timer') {
                $period = (float) $rule->when;
                $elapsed += $dt;
                $this->updates[$index][2] = fmod($elapsed, $period);
                if ($elapsed < $period) {
                    continue;
                }
            } elseif ($rule->event === 'input' && !$input->isActionJustPressed($rule->when)) {
                continue;
            }
            $this->pending[] = [$node, $rule];
        }
        // Signals and spawns caused by these actions are handled on the next update.
        $jobs = $this->pending;
        $this->pending = [];
        $activation = $this->activation;
        foreach ($jobs as [$node, $rule]) {
            if ($activation !== $this->activation) {
                break;
            }
            if ($scene->contains($node)) {
                try {
                    $rule->run($game, $node, $dt);
                } catch (InvalidArgumentException|RuntimeException $error) {
                    $scene->status = $node->name . ' / ' . $error->getMessage();
                }
            }
        }
    }
}
