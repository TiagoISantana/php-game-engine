<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use GameEngine\Animation\AnimationPlayer;
use GameEngine\Animation\AnimationTree;
use GameEngine\Scene\Entity;
use GameEngine\Scene\Scene;
use GameEngine\Scene\Skeleton3D;
use GameEngine\Scene\TransformSnapshot;
use InvalidArgumentException;
use RuntimeException;

/** @internal Plays a draft on the graph workspace's isolated scene. */
final class AnimationGraphPreview
{
    private const SOURCE_PREVIEW_SECONDS = 0.35;

    private array $definition = [];
    private float $blendPosition = 0.0;
    private ?AnimationPlayer $player = null;
    /** @var array<int, array{Entity, TransformSnapshot}> */
    private array $poses = [];
    /** @var list<Entity> */
    private array $frameRoots = [];
    private bool $playing = false;
    private bool $loop = false;
    private float $position = 0.0;
    private float $duration = 0.0;
    private ?int $transition = null;
    private float $leadIn = 0.0;
    private bool $destinationStarted = false;

    public function __construct(
        private readonly Scene $scene,
        private readonly AnimationTree $tree,
        private readonly FlyCamera $camera,
    ) {
    }

    public function synchronize(array $definition): void
    {
        $blendPosition = (float) $definition['blendPosition'];
        unset($definition['layout'], $definition['enabled'], $definition['blendPosition']);
        if ($definition !== $this->definition) {
            $this->stop();
            $playerChanged = $definition['player'] !== ($this->definition['player'] ?? null);
            $this->definition = $definition;
            if ($playerChanged) {
                $node = $this->scene->findNode($definition['player'], $this->tree->parent());
                $this->setPlayer($node instanceof AnimationPlayer ? $node : null);
            }
        }
        if ($blendPosition !== $this->blendPosition) {
            $this->blendPosition = $this->tree->blendPosition = $blendPosition;
            if ($this->duration > 0.0) {
                $this->restorePoses();
                if ($this->leadIn > 0.0 && $this->destinationStarted) {
                    $this->rewindToSource();
                }
                $this->sampleAt($this->position, showEndFrame: !$this->playing);
            }
        }
    }

    public function state(): ?string
    {
        return $this->duration > 0.0 ? $this->tree->state() : null;
    }

    public function activeTransition(): ?int
    {
        $range = $this->fadeRange();
        return $range !== null && $this->position < $range[1] ? $this->transition : null;
    }

    public function position(): float
    {
        return $this->position;
    }

    public function duration(): float
    {
        return $this->duration;
    }

    /** @return array{float, float}|null */
    public function fadeRange(): ?array
    {
        if ($this->transition === null) {
            return null;
        }
        $end = $this->leadIn + $this->definition['transitions'][$this->transition]['duration'];
        return [$this->leadIn, min($this->duration, $end)];
    }

    public function isPlaying(): bool
    {
        return $this->playing;
    }

    public function toggle(?string $state): void
    {
        if ($this->duration > 0.0) {
            if (!$this->playing && $this->position >= $this->duration) {
                $this->restorePoses();
                $this->sampleAt(0.0);
            }
            $this->playing = !$this->playing;
        } elseif ($state !== null) {
            $this->play($state);
        } else {
            throw new RuntimeException('Add a state to start preview playback.');
        }
    }

    public function play(string $state): void
    {
        [$duration, $loop] = $this->stateRange($state);
        $this->stop();
        $this->configureState($state);
        $this->duration = $duration;
        $this->loop = $loop;
        $this->sampleAt(0.0);
        $this->playing = true;
    }

    public function testTransition(int $index): void
    {
        $edge = $this->definition['transitions'][$index];
        [$duration] = $this->stateRange($edge['to']);
        $alreadyAtSource = $this->state() === $edge['from'];
        if (!$alreadyAtSource) {
            $this->play($edge['from']);
        }
        $this->transition = $index;
        $this->leadIn = $alreadyAtSource ? 0.0 : self::SOURCE_PREVIEW_SECONDS * max(0.0, $this->player->speed);
        $this->destinationStarted = false;
        if ($alreadyAtSource) {
            $this->beginTransition();
        }
        $this->duration = min(PHP_FLOAT_MAX, $this->leadIn + max($edge['duration'], $duration));
        $this->loop = false;
        $this->playing = true;
        $this->sampleAt(0.0);
    }

    public function seek(float $position): void
    {
        if ($this->duration === 0.0) {
            return;
        }
        $this->playing = false;
        $this->restorePoses();
        $this->sampleAt(max(0.0, min($this->duration, $position)), showEndFrame: true);
    }

    public function stepFrame(bool $forward): void
    {
        if (!$this->playing) {
            $frame = 1.0 / AnimationUi::FRAME_RATE;
            $this->seek($this->position + ($forward ? $frame : -$frame));
        }
    }

    public function update(float $delta): void
    {
        if (!$this->playing || $delta <= 0.0) {
            return;
        }
        $next = $this->position + $delta * max(0.0, $this->player->speed);
        if ($next >= $this->duration) {
            $next = $this->loop ? fmod($next, $this->duration) : $this->duration;
            $this->playing = $this->loop;
        }
        $this->sampleAt($next, showEndFrame: !$this->playing);
    }

    public function stop(): void
    {
        if ($this->duration > 0.0) {
            $this->restorePoses();
        }
        $this->playing = $this->loop = $this->destinationStarted = false;
        $this->transition = null;
        $this->position = $this->duration = $this->leadIn = $this->scene->effectTime = 0.0;
    }

    public function frame(): void
    {
        $this->camera->frame($this->scene, ...$this->frameRoots);
    }

    private function sampleAt(float $position, bool $showEndFrame = false): void
    {
        $stateTime = $position;
        if ($this->transition !== null) {
            if ($position >= $this->leadIn) {
                if (!$this->destinationStarted) {
                    $this->tree->sampleAt($this->scene, $this->player, $this->leadIn);
                    $this->beginTransition();
                }
                $stateTime -= $this->leadIn;
            } elseif ($this->destinationStarted) {
                $this->rewindToSource();
            }
        }
        $this->position = $this->scene->effectTime = $position;
        $this->tree->sampleAt($this->scene, $this->player, $stateTime, $showEndFrame);
    }

    private function beginTransition(): void
    {
        $this->tree->travelTransition($this->transition);
        $this->destinationStarted = true;
    }

    private function rewindToSource(): void
    {
        $this->configureState($this->definition['transitions'][$this->transition]['from']);
        $this->destinationStarted = false;
    }

    private function configureState(string $state): void
    {
        $this->tree->configure(array_replace($this->definition, ['initial' => $state, 'blendPosition' => $this->blendPosition]));
    }

    private function restorePoses(): void
    {
        foreach ($this->poses as [$node, $pose]) {
            $pose->applyTo($node);
        }
    }

    /** @return array{float, bool} */
    private function stateRange(string $state): array
    {
        $player = $this->player ?? throw new RuntimeException('Choose an AnimationPlayer to preview.');
        $source = $this->definition['states'][$state] ?? throw new RuntimeException('Choose a state to preview.');
        $duration = 0.0;
        $loop = false;
        foreach (is_string($source) ? [$source] : array_column($source, 1) as $name) {
            try {
                $clip = $player->clip($name);
            } catch (InvalidArgumentException) {
                throw new RuntimeException('Choose an available clip for ' . $state . '.');
            }
            $duration = max($duration, $clip->duration);
            $loop = $loop || $clip->loop;
        }
        return [$duration, $loop];
    }

    private function setPlayer(?AnimationPlayer $player): void
    {
        $this->player = $player;
        $this->poses = $paths = $roots = [];
        foreach ($player?->definition()['clips'] ?? [] as ['tracks' => $tracks]) {
            foreach ($tracks as ['node' => $path]) {
                $paths[$path] = $path;
            }
        }
        $parent = $player?->parent();
        foreach ($paths as $path) {
            $node = $this->scene->findNode($path, $parent);
            if ($node === null) {
                continue;
            }
            $this->poses[spl_object_id($node)] ??= [$node, TransformSnapshot::capture($node)];
            $root = $node;
            for ($ancestor = $node; $ancestor !== null; $ancestor = $ancestor->parent()) {
                if ($ancestor instanceof Skeleton3D) {
                    $root = $ancestor;
                    break;
                }
            }
            $roots[spl_object_id($root)] = $root;
        }
        $this->frameRoots = $roots === [] && $parent !== null ? [$parent] : array_values($roots);
        $this->frame();
    }
}
