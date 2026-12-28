<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Animation\AnimationPlayer;
use GameEngine\Animation\AnimationTree;
use GameEngine\Input;
use GameEngine\Rendering\ViewportBounds;
use GameEngine\Rendering\ViewportProjection;
use GameEngine\Scene\Scene;
use GL\VectorGraphics\VGContext;
use InvalidArgumentException;
use RuntimeException;

/** @internal Visual authoring of animation states and directed transitions. */
final class AnimationGraphEditor
{
    private const HEADER = 44;
    private const STATUS = 28;
    private const NODE_WIDTH = 148;
    private const NODE_HEIGHT = 67;
    private const POINT_ROW = 34;
    private const PREVIEW_BAR = 34;
    private const SCRUB_BAR = 30;
    private const PLAYBACK = [111, 225, 171, 255];

    private array $definition;
    private readonly AnimationHistory $history;
    private readonly AnimationGraphPreview $preview;
    private readonly FlyCamera $previewCamera;
    private bool $showPreview = true;
    private ?string $state = null;
    private ?int $transition = null;
    private ?string $connecting = null;
    private ?array $drag = null;
    private float $zoom = 1.0;
    private float $panX = 0.0;
    private float $panY = 0.0;
    private float $cursorX = 0.0;
    private float $cursorY = 0.0;
    private int $firstPoint = 0;
    private TextDialog|AnimationChoice|null $dialog = null;
    private string $message = '';
    private bool $framePending = true;

    /** @param Closure(array): void $apply */
    public function __construct(public readonly Scene $scene, private readonly AnimationTree $tree, private readonly Closure $apply)
    {
        $this->definition = $tree->definition();
        $this->definition['transitions'] = array_values($this->definition['transitions']);
        $this->history = new AnimationHistory();
        $this->previewCamera = new FlyCamera();
        $this->preview = new AnimationGraphPreview($scene, $tree, $this->previewCamera);
        $this->preview->synchronize($this->definition);
        $first = array_key_first($this->definition['states']);
        $this->state = $this->definition['initial'] ?? ($first === null ? null : (string) $first);
    }

    /** @param array{int, int, int, int} $window */
    public function viewport(array $window): ?ViewportProjection
    {
        $layout = $this->layout($window[0], $window[1]);
        if ($layout['preview'] === null) {
            return null;
        }
        [$left, $top, $width, $height] = $layout['preview'];
        return ViewportProjection::perspective($this->scene, new ViewportBounds($left, $top, $width, $height, $window));
    }

    public function update(Input $input, float $delta, int $width, int $height): bool
    {
        if ($this->dialog !== null) {
            $dialog = $this->dialog;
            if ($dialog->update($input, $width, $height) && $this->dialog === $dialog) {
                $this->dialog = null;
            }
            $this->preview->synchronize($this->definition);
            return false;
        }
        if (!$input->isFocused()) {
            $this->finishDrag();
            return false;
        }
        $layout = $this->layout($width, $height);
        if ($this->framePending) {
            $this->frame($layout);
            $this->framePending = false;
        }
        [$this->cursorX, $this->cursorY] = $input->cursorPosition();
        $this->scroll($input, $delta, $layout);
        foreach ($input->events() as $event) {
            if (isset($event['key'])) {
                if ($this->keyPress($event['key'], $event['modifiers'])) {
                    return true;
                }
            } elseif (isset($event['button']) && $this->pointer($event, $layout)) {
                return true;
            }
            if ($this->dialog !== null) {
                break;
            }
        }
        if ($this->drag !== null && $input->isMouseDown($this->drag['button'])) {
            $this->dragTo($this->cursorX, $this->cursorY, $layout);
        }
        $this->preview->synchronize($this->definition);
        if ($this->dialog === null) {
            $this->preview->update($delta);
        }
        return false;
    }

    private function keyPress(int $key, int $modifiers): bool
    {
        $this->finishDrag();
        $command = ($modifiers & (GLFW_MOD_SUPER | GLFW_MOD_CONTROL)) !== 0;
        if ($command && $key === GLFW_KEY_S) {
            return $this->save();
        }
        if ($command && $key === GLFW_KEY_Z) {
            $definition = $this->history->step($this->definition, ($modifiers & GLFW_MOD_SHIFT) !== 0);
            if ($definition !== null) {
                $this->message = '';
                $this->definition = $definition;
                $this->clearSelection();
            }
        } elseif ($key === GLFW_KEY_ESCAPE) {
            if ($this->connecting !== null) {
                $this->connecting = null;
                $this->message = '';
            } elseif ($this->preview->state() !== null) {
                $this->preview->stop();
            } else {
                $this->message = 'Use Apply to keep edits or Cancel to close.';
            }
        } elseif ($key === GLFW_KEY_SPACE) {
            $this->previewAction('playPreview');
        } elseif ($key === GLFW_KEY_LEFT || $key === GLFW_KEY_RIGHT) {
            $this->preview->stepFrame($key === GLFW_KEY_RIGHT);
        } elseif ($key === GLFW_KEY_DELETE || $key === GLFW_KEY_BACKSPACE) {
            $this->removeSelection();
        }
        return false;
    }

    private function pointer(array $event, array $layout): bool
    {
        ['button' => $button, 'action' => $action, 'x' => $x, 'y' => $y] = $event;
        if ($action === GLFW_RELEASE && $button === ($this->drag['button'] ?? null)) {
            $this->dragTo($x, $y, $layout);
            $this->finishDrag();
        }
        if ($action !== GLFW_PRESS) {
            return false;
        }
        $canvas = AnimationUi::hit($layout['canvas'], $x, $y);
        if ($canvas && ($button === GLFW_MOUSE_BUTTON_MIDDLE || $button === GLFW_MOUSE_BUTTON_RIGHT)) {
            $this->drag = ['kind' => 'pan', 'button' => $button, 'x' => $x, 'y' => $y];
            return false;
        }
        if ($button !== GLFW_MOUSE_BUTTON_LEFT) {
            return false;
        }
        $this->message = '';
        foreach ($this->buttons($layout) as $id => [$bounds]) {
            if (AnimationUi::hit($bounds, $x, $y)) {
                return $this->action($id, $layout);
            }
        }
        if ($layout['scrubber'] !== null && AnimationUi::hit($layout['scrubber'], $x, $y)) {
            [$left, , $span] = $this->scrubTrack($layout['scrubber']);
            if ($this->preview->duration() > 0.0 && $x >= $left - 8 && $x <= $left + $span + 8) {
                $this->seekPreview($x, $layout['scrubber']);
                $this->drag = ['kind' => 'scrub', 'button' => $button, 'x' => $x, 'y' => $y];
            }
        } elseif ($canvas) {
            $this->pressCanvas($x, $y, $layout);
        } elseif ($layout['preview'] !== null && AnimationUi::hit($layout['preview'], $x, $y)) {
            $this->drag = ['kind' => 'look', 'button' => $button, 'x' => $x, 'y' => $y];
        }
        return false;
    }

    private function pressCanvas(float $x, float $y, array $layout): void
    {
        foreach (array_reverse(array_keys($this->definition['states'])) as $key) {
            $name = (string) $key;
            $box = $this->nodeBox($name, $layout);
            [$outX, $outY] = $this->port($box, output: true);
            [$inX, $inY] = $this->port($box, output: false);
            if ($this->connecting !== null && (hypot($x - $inX, $y - $inY) <= 10 || AnimationUi::hit($box, $x, $y))) {
                $this->connect($name);
                return;
            }
            if (hypot($x - $outX, $y - $outY) <= 10) {
                $this->selectState($name);
                $this->connecting = $name;
                $this->drag = ['kind' => 'connect', 'button' => GLFW_MOUSE_BUTTON_LEFT, 'x' => $x, 'y' => $y];
                return;
            }
            if (AnimationUi::hit($box, $x, $y)) {
                $this->selectState($name);
                $this->drag = ['kind' => 'node', 'button' => GLFW_MOUSE_BUTTON_LEFT, 'name' => $name,
                    'x' => $x, 'y' => $y, 'position' => $this->position($name), 'before' => $this->definition];
                return;
            }
        }
        $this->connecting = null;
        $closest = 9.0;
        $selection = null;
        foreach ($this->definition['transitions'] as $index => $edge) {
            $curve = $this->edge($index, $edge, $layout);
            [$labelBounds] = $this->edgeLabel($edge, $curve);
            if (AnimationUi::hit($labelBounds, $x, $y)) {
                $this->selectTransition($index);
                return;
            }
            $point = $curve[0];
            for ($i = 1; $i <= 16; ++$i) {
                $next = self::curvePoint($curve, $i / 16.0);
                $distance = self::segmentDistance($point, $next, $x, $y);
                if ($distance < $closest) {
                    $closest = $distance;
                    $selection = $index;
                }
                $point = $next;
            }
        }
        $this->state = null;
        $this->transition = $selection;
    }

    private function dragTo(float $x, float $y, array $layout): void
    {
        $drag = $this->drag;
        $dx = $x - $drag['x'];
        $dy = $y - $drag['y'];
        if ($drag['kind'] === 'pan') {
            $this->panX += $dx;
            $this->panY += $dy;
            $this->drag['x'] = $x;
            $this->drag['y'] = $y;
        } elseif ($drag['kind'] === 'look') {
            $this->previewCamera->look($this->scene, $dx, $dy);
            $this->drag['x'] = $x;
            $this->drag['y'] = $y;
        } elseif ($drag['kind'] === 'scrub' && $layout['scrubber'] !== null && $dx !== 0.0) {
            $this->seekPreview($x, $layout['scrubber']);
            $this->drag['x'] = $x;
        } elseif ($drag['kind'] === 'node' && (abs($dx) + abs($dy) > 2 || $this->definition !== $drag['before'])) {
            $position = $drag['position'];
            $this->definition['layout'][$drag['name']] = [$position[0] + $dx / $this->zoom, $position[1] + $dy / $this->zoom];
        } elseif ($drag['kind'] === 'connect' && $this->connecting !== null && hypot($dx, $dy) >= 12) {
            foreach (array_reverse(array_keys($this->definition['states'])) as $key) {
                $name = (string) $key;
                $box = $this->nodeBox($name, $layout);
                [$portX, $portY] = $this->port($box, output: false);
                if (hypot($x - $portX, $y - $portY) <= 10) {
                    $this->connect($name);
                    break;
                }
            }
        }
    }

    private function finishDrag(): void
    {
        if (($this->drag['kind'] ?? null) === 'node') {
            $this->history->record($this->drag['before'], $this->definition);
        }
        $this->drag = null;
    }

    private function seekPreview(float $x, array $bounds): void
    {
        [$left, , $width] = $this->scrubTrack($bounds);
        $fraction = max(0.0, min(1.0, ($x - $left) / $width));
        $this->preview->seek($fraction * $this->preview->duration());
    }

    private function scroll(Input $input, float $delta, array $layout): void
    {
        $wheel = $input->scrollY();
        if ($wheel === 0.0) {
            return;
        }
        if (AnimationUi::hit($layout['canvas'], $this->cursorX, $this->cursorY)) {
            $previous = $this->zoom;
            $this->zoom = max(0.42, min(2.5, $previous * (1.13 ** max(-12.0, min(12.0, $wheel)))));
            $factor = $this->zoom / $previous;
            $this->panX = $this->cursorX - ($this->cursorX - $this->panX) * $factor;
            $relativeY = $this->cursorY - $layout['canvas'][1];
            $this->panY = $relativeY - ($relativeY - $this->panY) * $factor;
        } elseif ($layout['preview'] !== null && AnimationUi::hit($layout['preview'], $this->cursorX, $this->cursorY)) {
            $this->previewCamera->move($this->scene, $input, $delta, $wheel, keyboard: false);
        } elseif ($this->cursorX >= $layout['canvas'][2] && $this->cursorY >= $layout['top'] && $this->cursorY < $layout['bottom']
            && is_array($state = $this->selectedState())) {
            $this->firstPoint = max(0, min(count($state) - $this->visiblePoints($layout), $this->firstPoint - (int) round($wheel * 2)));
        }
    }

    private function action(string $id, array $layout): bool
    {
        if ($id === 'apply') {
            return $this->save();
        }
        if ($id === 'cancel') {
            return true;
        }
        if (in_array($id, ['togglePreview', 'playPreview', 'stopPreview', 'framePreview', 'previewState', 'previewTransition'], true)) {
            $this->previewAction($id);
            return false;
        }
        if (str_starts_with($id, 'point:')) {
            [, $operation, $index] = explode(':', $id);
            $this->editBlendPoint($operation, (int) $index);
            return false;
        }
        $before = $this->definition;
        match ($id) {
            'player' => $this->choosePlayer(),
            'enabled' => $this->definition['enabled'] = !$this->definition['enabled'],
            'blend' => $this->editBlendValue(),
            'state' => $this->addState(false, $layout),
            'blendState' => $this->addState(true, $layout),
            'frame' => $this->frame($layout),
            'name' => $this->renameState(),
            'clip' => $this->chooseClipForState(),
            'initial' => $this->definition['initial'] = $this->definition['initial'] === $this->state ? null : $this->state,
            'remove' => $this->removeSelection(),
            'addPoint' => $this->addBlendPoint(),
            'duration' => $this->editTransitionDuration(),
            'event' => $this->editTransitionEvent(),
            'duplicateTransition' => $this->duplicateTransition(),
            default => null,
        };
        if ($id !== 'remove') {
            $this->history->record($before, $this->definition);
        }
        return false;
    }

    private function previewAction(string $id): void
    {
        $this->message = '';
        if ($id === 'togglePreview' && $this->showPreview) {
            $this->showPreview = false;
            $this->preview->stop();
            $this->framePending = true;
            return;
        }
        if (!$this->showPreview) {
            $this->showPreview = true;
            $this->framePending = true;
        }
        try {
            $this->preview->synchronize($this->definition);
            $firstState = array_key_first($this->definition['states']);
            match ($id) {
                'playPreview' => $this->preview->toggle($this->definition['initial'] ?? $this->state ?? ($firstState === null ? null : (string) $firstState)),
                'stopPreview' => $this->preview->stop(),
                'framePreview' => $this->preview->frame(),
                'previewState' => $this->preview->play($this->state),
                'previewTransition' => $this->preview->testTransition($this->transition),
                default => null,
            };
        } catch (RuntimeException | InvalidArgumentException $exception) {
            $this->message = $exception->getMessage();
        }
    }

    private function choosePlayer(): void
    {
        $labels = ['' => 'Unassigned'];
        foreach ($this->scene->tree() as [$node]) {
            if (!$node instanceof AnimationPlayer || ($path = $this->scene->pathTo($node, $this->tree->parent())) === null) {
                continue;
            }
            $labels[$path] = $this->scene->pathTo($node) ?? $path;
        }
        $this->dialog = new AnimationChoice('Animation Player', $labels, function (string $path): void {
            $before = $this->definition;
            $this->definition['player'] = $path;
            $this->history->record($before, $this->definition);
        });
    }

    private function player(): ?AnimationPlayer
    {
        if ($this->definition['player'] === '') {
            return null;
        }
        $node = $this->scene->findNode($this->definition['player'], $this->tree->parent());
        return $node instanceof AnimationPlayer ? $node : null;
    }

    /** @return array<string|int, string> */
    private function clips(): array
    {
        $names = [];
        foreach (array_keys($this->player()?->definition()['clips'] ?? []) as $name) {
            $names[$name] = (string) $name;
        }
        return $names;
    }

    private function addState(bool $blend, array $layout): void
    {
        $first = array_key_first($this->clips());
        if ($first === null) {
            $this->message = 'Choose an AnimationPlayer with at least one clip.';
            return;
        }
        $base = $blend ? 'Blend' : (string) $first;
        $name = $base;
        for ($suffix = 2; isset($this->definition['states'][$name]); ++$suffix) {
            $name = $base . ' ' . $suffix;
        }
        $this->definition['states'][$name] = $blend ? [[0.0, (string) $first]] : (string) $first;
        $number = count($this->definition['states']) - 1;
        $offset = ($number % 5) * 24;
        $this->definition['layout'][$name] = [
            ($layout['canvas'][2] / 2 - $this->panX + $offset) / $this->zoom - self::NODE_WIDTH / 2,
            ($layout['canvas'][3] / 2 - $this->panY + $offset) / $this->zoom - self::NODE_HEIGHT / 2,
        ];
        if ($number === 0) {
            $this->definition['initial'] = $name;
        }
        $this->selectState($name);
    }

    private function renameState(): void
    {
        $old = $this->state;
        $this->dialog = new TextDialog('Rename State', 'State name', 'Apply', function (string $name) use ($old): void {
            if ($name === $old) {
                return;
            }
            if ($name === '' || isset($this->definition['states'][$name])) {
                throw new RuntimeException('Enter a unique state name.');
            }
            $before = $this->definition;
            $position = $this->position($old);
            $states = [];
            foreach ($this->definition['states'] as $key => $state) {
                $states[(string) $key === $old ? $name : $key] = $state;
            }
            $this->definition['states'] = $states;
            unset($this->definition['layout'][$old]);
            $this->definition['layout'][$name] = $position;
            foreach ($this->definition['transitions'] as &$edge) {
                foreach (['from', 'to'] as $endpoint) {
                    if ($edge[$endpoint] === $old) {
                        $edge[$endpoint] = $name;
                    }
                }
            }
            unset($edge);
            if ($this->definition['initial'] === $old) {
                $this->definition['initial'] = $name;
            }
            $this->selectState($name);
            $this->history->record($before, $this->definition);
        }, path: $old, placeholder: 'State name');
    }

    private function chooseClipForState(): void
    {
        $state = $this->state;
        $this->dialog = new AnimationChoice('Choose State Clip', $this->clips(), function (string $clip) use ($state): void {
            $before = $this->definition;
            $this->definition['states'][$state] = $clip;
            $this->history->record($before, $this->definition);
        });
    }

    private function editBlendValue(): void
    {
        $this->dialog = AnimationUi::numericField('Blend Position', 'Default value for 1D blend states', $this->definition['blendPosition'], function (float $value): void {
            $before = $this->definition;
            $this->definition['blendPosition'] = $value;
            $this->history->record($before, $this->definition);
        });
    }

    private function addBlendPoint(): void
    {
        $state = $this->selectedState();
        $first = array_key_first($this->clips());
        if (!is_array($state) || $first === null) {
            $this->message = 'Choose an AnimationPlayer with at least one clip.';
            return;
        }
        $last = $state[array_key_last($state)][0];
        $next = $last + max(1.0, abs($last) * 0.01);
        if (!is_finite($next)) {
            $this->message = 'Move the last point to a smaller coordinate.';
            return;
        }
        $this->definition['states'][$this->state][] = [$next, (string) $first];
        $this->firstPoint = count($state);
    }

    private function editBlendPoint(string $operation, int $index): void
    {
        $name = $this->state;
        $points = $this->selectedState();
        if (!is_array($points) || !isset($points[$index])) {
            return;
        }
        if ($operation === 'delete') {
            if (count($points) < 2) {
                $this->message = 'A blend state needs at least one point.';
                return;
            }
            $before = $this->definition;
            array_splice($this->definition['states'][$name], $index, 1);
            $this->firstPoint = min($this->firstPoint, count($points) - 2);
            $this->history->record($before, $this->definition);
        } elseif ($operation === 'clip') {
            $this->dialog = new AnimationChoice('Choose Blend Clip', $this->clips(), function (string $clip) use ($name, $index): void {
                $before = $this->definition;
                $this->definition['states'][$name][$index][1] = $clip;
                $this->history->record($before, $this->definition);
            });
        } else {
            $this->dialog = AnimationUi::numericField('Blend Point', 'Coordinate in the 1D blend space', $points[$index][0],
                function (float $coordinate) use ($name, $index, $points): void {
                    foreach ($points as $i => [$value]) {
                        if ($i !== $index && $value == $coordinate) {
                            throw new RuntimeException('Each blend point needs its own coordinate.');
                        }
                    }
                    $before = $this->definition;
                    $points[$index][0] = $coordinate;
                    usort($points, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
                    $this->definition['states'][$name] = $points;
                    $this->history->record($before, $this->definition);
                });
        }
    }

    private function connect(string $destination): void
    {
        $source = $this->connecting;
        $this->connecting = null;
        if ($source === null) {
            return;
        }
        foreach ($this->definition['transitions'] as $index => $edge) {
            if ($edge['from'] === $source && $edge['to'] === $destination) {
                $this->selectTransition($index);
                return;
            }
        }
        $before = $this->definition;
        $index = count($this->definition['transitions']);
        $this->definition['transitions'][] = ['from' => $source, 'to' => $destination, 'duration' => 0.25];
        $this->selectTransition($index);
        $this->history->record($before, $this->definition);
    }

    private function editTransitionDuration(): void
    {
        $index = $this->transition;
        $this->dialog = AnimationUi::numericField('Transition Duration', 'Crossfade in seconds',
            $this->definition['transitions'][$index]['duration'], function (float $duration) use ($index): void {
                if ($duration < 0.0) {
                    throw new RuntimeException('Duration must be zero or greater.');
                }
                $before = $this->definition;
                $this->definition['transitions'][$index]['duration'] = $duration;
                $this->history->record($before, $this->definition);
            });
    }

    private function editTransitionEvent(): void
    {
        $index = $this->transition;
        $this->dialog = new TextDialog('Transition Event', 'Event name used by trigger()', 'Apply', function (string $name) use ($index): void {
            $before = $this->definition;
            if ($name === '') {
                unset($this->definition['transitions'][$index]['event']);
            } else {
                $this->definition['transitions'][$index]['event'] = $name;
            }
            $this->history->record($before, $this->definition);
        }, path: $this->definition['transitions'][$index]['event'] ?? '', placeholder: 'Optional event name');
    }

    private function duplicateTransition(): void
    {
        $edge = $this->definition['transitions'][$this->transition];
        unset($edge['event']);
        $this->definition['transitions'][] = $edge;
        $this->selectTransition(array_key_last($this->definition['transitions']));
    }

    private function removeSelection(): void
    {
        $before = $this->definition;
        if ($this->transition !== null) {
            array_splice($this->definition['transitions'], $this->transition, 1);
        } elseif ($this->state !== null) {
            $name = $this->state;
            unset($this->definition['states'][$name], $this->definition['layout'][$name]);
            $this->definition['transitions'] = array_values(array_filter($this->definition['transitions'],
                static fn (array $edge): bool => $edge['from'] !== $name && $edge['to'] !== $name));
            if ($this->definition['initial'] === $name) {
                $this->definition['initial'] = null;
            }
        }
        $this->clearSelection();
        $this->history->record($before, $this->definition);
    }

    private function save(): bool
    {
        $this->finishDrag();
        try {
            $record = $this->definition;
            $record['transitions'] = array_values($record['transitions']);
            $player = $this->player();
            if ($record['enabled'] && $record['initial'] !== null && $player !== null) {
                foreach ($record['states'] as $name => $state) {
                    $clips = is_string($state) ? [$state] : array_column($state, 1);
                    foreach ($clips as $clip) {
                        try {
                            $player->clip($clip);
                        } catch (InvalidArgumentException) {
                            throw new RuntimeException('Choose an available clip for ' . $name . '.');
                        }
                    }
                }
            }
            if (($record['layout'] ?? []) === []) {
                unset($record['layout']);
            }
            ($this->apply)($record);
            return true;
        } catch (RuntimeException | InvalidArgumentException $exception) {
            $this->message = $exception->getMessage();
            return false;
        }
    }

    private function selectedState(): string|array|null
    {
        return $this->state === null ? null : ($this->definition['states'][$this->state] ?? null);
    }

    private function selectState(string $name): void
    {
        $this->clearSelection();
        $this->state = $name;
    }

    private function selectTransition(int $index): void
    {
        $this->clearSelection();
        $this->transition = $index;
    }

    private function clearSelection(): void
    {
        $this->state = $this->transition = $this->connecting = null;
        $this->firstPoint = 0;
    }

    /** @return array{float, float} */
    private function position(string $name): array
    {
        if (isset($this->definition['layout'][$name])) {
            return $this->definition['layout'][$name];
        }
        $index = array_search($name, array_map(strval(...), array_keys($this->definition['states'])), true);
        return [40.0 + ((int) $index % 3) * 208, 60.0 + intdiv((int) $index, 3) * 132];
    }

    private function frame(array $layout): void
    {
        $positions = [];
        foreach (array_keys($this->definition['states']) as $name) {
            $positions[] = $this->position((string) $name);
        }
        if ($positions === []) {
            $this->zoom = 1.0;
            $this->panX = $this->panY = 0.0;
            return;
        }
        $xs = array_column($positions, 0);
        $ys = array_column($positions, 1);
        $left = min($xs);
        $top = min($ys);
        $w = max($xs) - $left + self::NODE_WIDTH;
        $h = max($ys) - $top + self::NODE_HEIGHT;
        $this->zoom = min(1.0, max(0.1, ($layout['canvas'][2] - 42) / $w), max(0.1, ($layout['canvas'][3] - 42) / $h));
        $this->panX = ($layout['canvas'][2] - $w * $this->zoom) / 2 - $left * $this->zoom;
        $this->panY = ($layout['canvas'][3] - $h * $this->zoom) / 2 - $top * $this->zoom;
    }

    private function layout(int $width, int $height): array
    {
        $top = $this->tools($width)['togglePreview'][0][1] + 32;
        $side = min(248, max(150, intdiv($width, 3)));
        $bottom = max($top + 1, $height - self::STATUS);
        $left = max(1, $width - $side);
        $canvasTop = $top;
        $preview = $scrubber = null;
        $bodyHeight = $bottom - $top - self::PREVIEW_BAR - self::SCRUB_BAR;
        if ($this->showPreview && $bodyHeight >= 84 && $left >= 116) {
            $previewHeight = min(280, intdiv($bodyHeight, 2));
            $preview = [0, $top + self::PREVIEW_BAR, $left, $previewHeight];
            $scrubber = [0, $preview[1] + $previewHeight, $left, self::SCRUB_BAR];
            $canvasTop = $scrubber[1] + self::SCRUB_BAR;
        }
        return ['canvas' => [0, $canvasTop, $left, $bottom - $canvasTop], 'preview' => $preview, 'scrubber' => $scrubber,
            'side' => $side, 'top' => $top, 'bottom' => $bottom, 'width' => $width];
    }

    private function nodeBox(string $name, array $layout): array
    {
        [$x, $y] = $this->position($name);
        return [$this->panX + $x * $this->zoom, $layout['canvas'][1] + $this->panY + $y * $this->zoom,
            self::NODE_WIDTH * $this->zoom, self::NODE_HEIGHT * $this->zoom];
    }

    private function port(array $bounds, bool $output): array
    {
        return [$bounds[0] + ($output ? $bounds[2] : 0), $bounds[1] + $bounds[3] * 0.59];
    }

    /** @return array{array{float,float},array{float,float},array{float,float},array{float,float}} */
    private function edge(int $index, array $edge, array $layout): array
    {
        $start = $this->port($this->nodeBox($edge['from'], $layout), output: true);
        $end = $this->port($this->nodeBox($edge['to'], $layout), output: false);
        $band = 0;
        foreach ($this->definition['transitions'] as $i => $other) {
            if ($i === $index) {
                break;
            }
            if ($other['from'] === $edge['from'] && $other['to'] === $edge['to']) {
                ++$band;
            }
        }
        $bend = $end[0] < $start[0] ? -(78 + 26 * $band) * $this->zoom : (24 + 26 * $band) * $this->zoom;
        $reach = max(26.0, min(110.0, abs($end[0] - $start[0]) * 0.48)) * min(1.0, $this->zoom);
        $height = $end[1] - $start[1];
        if ($end[0] < $start[0] && abs($height) > self::NODE_HEIGHT * $this->zoom) {
            $bandOffset = $band * 26 * $this->zoom;
            return [$start, [$start[0] + $reach, $start[1] + $height * 0.35 + $bandOffset],
                [$end[0] - $reach, $end[1] - $height * 0.35 + $bandOffset], $end];
        }
        return [$start, [$start[0] + $reach, $start[1] + $bend], [$end[0] - $reach, $end[1] + $bend], $end];
    }

    private function edgeLabel(array $edge, array $curve): array
    {
        [$x, $y] = self::curvePoint($curve, 0.5);
        $text = ($edge['event'] ?? '') !== '' ? $edge['event'] : AnimationUi::number($edge['duration']) . 's';
        $width = min(116, strlen($text) * 8);
        return [[$x - $width / 2 - 4, $y - 16, $width + 8, 15], $text];
    }

    private static function curvePoint(array $curve, float $t): array
    {
        [$a, $b, $c, $d] = $curve;
        $p = 1.0 - $t;
        return [$p ** 3 * $a[0] + 3 * $p ** 2 * $t * $b[0] + 3 * $p * $t ** 2 * $c[0] + $t ** 3 * $d[0],
            $p ** 3 * $a[1] + 3 * $p ** 2 * $t * $b[1] + 3 * $p * $t ** 2 * $c[1] + $t ** 3 * $d[1]];
    }

    private static function segmentDistance(array $a, array $b, float $x, float $y): float
    {
        $dx = $b[0] - $a[0];
        $dy = $b[1] - $a[1];
        $length = $dx * $dx + $dy * $dy;
        $t = $length > 0.0 ? max(0.0, min(1.0, (($x - $a[0]) * $dx + ($y - $a[1]) * $dy) / $length)) : 0.0;
        return hypot($x - $a[0] - $t * $dx, $y - $a[1] - $t * $dy);
    }

    private function visiblePoints(array $layout): int
    {
        return max(1, intdiv(max(0, $layout['bottom'] - $layout['top'] - 169), self::POINT_ROW));
    }

    /** @return array<string, array{array, string, bool}> */
    private function tools(int $width): array
    {
        $path = $this->definition['player'];
        $player = $this->player();
        $playerLabel = $player?->name ?? ($path === '' ? 'Choose Player' : 'Player: ' . $path);
        $tools = [
            'player' => [min(212, max(124, $width - 470)), $playerLabel, false],
            'enabled' => [88, $this->definition['enabled'] ? 'Enabled' : 'Disabled', $this->definition['enabled']],
            'blend' => [113, 'Blend ' . AnimationUi::number($this->definition['blendPosition']), false],
            'state' => [82, '+ State', false], 'blendState' => [82, '+ Blend', false], 'frame' => [64, 'Frame', false],
            'togglePreview' => [82, 'Preview', $this->showPreview],
        ];
        $x = 10;
        $y = self::HEADER + 3;
        $buttons = [];
        foreach ($tools as $id => [$w, $label, $active]) {
            if ($x + $w > $width - 8 && $x > 10) {
                $x = 10;
                $y += 29;
            }
            $buttons[$id] = [[$x, $y, $w, 25], $label, $active];
            $x += $w + 6;
        }
        return $buttons;
    }

    /** @return array<string, array{array, string, bool}> */
    private function buttons(array $layout): array
    {
        $right = max(148, $layout['width'] - 103);
        $buttons = [
            'apply' => [[$right - 138, 8, 62, 28], 'Apply', true],
            'cancel' => [[$right - 70, 8, 70, 28], 'Cancel', false],
        ] + $this->tools($layout['width']);
        $left = $layout['canvas'][2] + 10;
        $top = $layout['top'];
        $side = max(1, $layout['side'] - 20);
        if ($layout['preview'] !== null) {
            $y = $top + 4;
            $playing = $this->preview->isPlaying();
            $controls = [
                'playPreview' => [[8, $y, 58, 26], $playing ? 'Pause' : 'Play', $playing],
                'stopPreview' => [[72, $y, 48, 26], 'Stop', false],
                'framePreview' => [[126, $y, 56, 26], 'Focus', false],
            ];
            $buttons += array_filter($controls, static fn (array $entry): bool => $entry[0][0] + $entry[0][2] <= $layout['canvas'][2] - 4);
        }
        if ($this->transition !== null) {
            $edge = $this->definition['transitions'][$this->transition];
            $buttons['previewTransition'] = [[$left, $top + 69, $side, 27], 'Test Fade', $this->preview->activeTransition() === $this->transition];
            $buttons['duration'] = [[$left, $top + 104, $side, 27], 'Fade ' . AnimationUi::number($edge['duration']) . 's', false];
            $buttons['event'] = [[$left, $top + 140, $side, 27], isset($edge['event']) ? 'Event ' . $edge['event'] : 'Set Event', false];
            $buttons['remove'] = [[$left, $top + 180, $side, 27], 'Remove Transition', false];
            $buttons['duplicateTransition'] = [[$left, $top + 215, $side, 27], 'Duplicate Transition', false];
        } elseif ($this->state !== null) {
            $state = $this->selectedState();
            $initial = $this->state === $this->definition['initial'];
            $buttons['name'] = [[$left, $top + 36, $side, 26], $this->state, false];
            $initialWidth = min(110, max(44, $side - 68));
            $initialLabel = $initialWidth < 102 ? 'Start' : ($initial ? 'Initial' : 'Set Initial');
            $buttons['initial'] = [[$left, $top + 69, $initialWidth, 26], $initialLabel, $initial];
            $removeWidth = min(72, $side - $initialWidth - 6);
            $buttons['remove'] = [[$left + $side - $removeWidth, $top + 69, $removeWidth, 26], 'Remove', false];
            $buttons['previewState'] = [[$left, $top + 104, $side, 27], 'Play State', $this->preview->state() === $this->state];
            if (is_string($state)) {
                $buttons['clip'] = [[$left, $top + 140, $side, 27], 'Clip ' . $state, false];
            } elseif (is_array($state)) {
                $buttons['addPoint'] = [[$left, $top + 140, 86, 25], '+ Point', false];
                $count = $this->visiblePoints($layout);
                $first = min($this->firstPoint, max(0, count($state) - $count));
                foreach (array_slice($state, $first, $count, true) as $index => [$coordinate, $clip]) {
                    $y = $top + 176 + ($index - $first) * self::POINT_ROW;
                    $buttons["point:coordinate:$index"] = [[$left, $y, 64, 25], AnimationUi::number($coordinate), false];
                    $buttons["point:clip:$index"] = [[$left + 70, $y, $side - 102, 25], $clip, false];
                    $buttons["point:delete:$index"] = [[$left + $side - 28, $y, 28, 25], 'X', false];
                }
            }
        }
        return array_filter($buttons, static fn (array $entry): bool => $entry[0][2] > 0
            && ($entry[0][1] < $layout['top'] || $entry[0][1] + $entry[0][3] <= $layout['bottom']));
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        $layout = $this->layout($width, $height);
        AnimationUi::rect($context, 0, 0, $width, $layout['top'], AnimationUi::PANEL);
        AnimationUi::text($context, 'AnimationTree / ' . $this->tree->name, 12, 17, $width - 265);
        $this->drawPreviewBar($context, $layout);
        if ($layout['scrubber'] !== null) {
            $this->drawScrubber($context, $layout['scrubber']);
        }
        $this->drawCanvas($context, $layout);
        $this->drawInspector($context, $layout);
        foreach ($this->buttons($layout) as [$bounds, $label, $active]) {
            AnimationUi::button($context, $bounds, $label, $active);
        }
        AnimationUi::rect($context, 0, $layout['bottom'], $width, self::STATUS, AnimationUi::PANEL);
        $tip = match (true) {
            $this->message !== '' => $this->message,
            $this->connecting !== null => 'Choose the destination input port. Esc cancels.',
            $this->preview->duration() > 0.0 && !$this->preview->isPlaying() => 'Left / Right step one frame. Space plays.',
            default => 'Select a state or connection to preview. Connect ports to add a transition.',
        };
        AnimationUi::text($context, $tip, 12, $layout['bottom'] + 9, $width - 24,
            $this->message === '' ? AnimationUi::MUTED : AnimationUi::WARM);
        $this->dialog?->draw($context, $width, $height);
    }

    private function drawPreviewBar(VGContext $context, array $layout): void
    {
        if ($layout['preview'] === null) {
            return;
        }
        $width = $layout['preview'][2];
        $top = $layout['top'];
        AnimationUi::rect($context, 0, $top, $width, self::PREVIEW_BAR, AnimationUi::PANEL);
        $state = $this->preview->state();
        $label = $state === null ? '3D Preview' : ($this->preview->isPlaying() ? 'Playing ' : 'Paused ') . $state;
        AnimationUi::text($context, $label, 194, $top + 12, $width - 202, $state === null ? AnimationUi::MUTED : self::PLAYBACK);
    }

    /** @return array{int, float, int} */
    private function scrubTrack(array $bounds): array
    {
        [, $top, $width, $height] = $bounds;
        $timeWidth = min(136, intdiv($width, 2));
        return [14, $top + $height / 2, $width - $timeWidth - 28];
    }

    private function drawScrubber(VGContext $context, array $bounds): void
    {
        [$x, $y, $width, $height] = $bounds;
        [$left, $center, $span] = $this->scrubTrack($bounds);
        AnimationUi::rect($context, $x, $y, $width, $height, AnimationUi::PANEL);
        AnimationUi::rect($context, $left, $center - 2, $span, 4, AnimationUi::LINE, 2);
        $textX = $left + $span + 12;
        $textWidth = $width - $textX - 6;
        $duration = $this->preview->duration();
        if ($duration <= 0.0) {
            AnimationUi::text($context, 'Play to scrub', $textX, $center - 5, $textWidth, AnimationUi::MUTED);
            return;
        }

        $time = $this->preview->position();
        $offset = ($time / $duration) * $span;
        AnimationUi::rect($context, $left, $center - 2, $offset, 4, AnimationUi::ACCENT, 2);
        if (($fade = $this->preview->fadeRange()) !== null) {
            $from = ($fade[0] / $duration) * $span;
            $to = ($fade[1] / $duration) * $span;
            AnimationUi::rect($context, $left + $from, $center - 2, max(2, $to - $from), 4, AnimationUi::WARM, 2);
        }
        $context->beginPath();
        $context->circle($left + $offset, $center, 6);
        $context->fillColori(...AnimationUi::TEXT);
        $context->fill();

        // Ignore floating-point noise at whole-frame durations before counting a partial last frame.
        $totalFrames = max(1.0, ceil(round($duration * AnimationUi::FRAME_RATE, 9)));
        $frame = $time >= $duration ? $totalFrames : round($time * AnimationUi::FRAME_RATE);
        $frameCount = sprintf('%.0f/%.0f', $frame, $totalFrames);
        $frameLabel = 'Frame ' . $frameCount;
        if (strlen($frameLabel) * 8 > $textWidth) {
            $frameLabel = $frameCount;
        }
        AnimationUi::text($context, sprintf('%.2f / %.2fs', $time, $duration), $textX, $center - 11, $textWidth, AnimationUi::MUTED);
        AnimationUi::text($context, $frameLabel, $textX, $center + 2, $textWidth);
    }

    private function drawCanvas(VGContext $context, array $layout): void
    {
        [$x, $y, $w, $h] = $layout['canvas'];
        AnimationUi::rect($context, $x, $y, $w, $h, AnimationUi::BODY);
        $context->save();
        $context->scissor($x, $y, $w, $h);
        $grid = max(18.0, 32.0 * $this->zoom);
        $color = [33, 43, 57, 255];
        for ($line = fmod($this->panX, $grid); $line < $w; $line += $grid) {
            AnimationUi::rect($context, $line, $y, 1, $h, $color);
        }
        for ($line = fmod($this->panY, $grid); $line < $h; $line += $grid) {
            AnimationUi::rect($context, $x, $y + $line, $w, 1, $color);
        }
        $activeTransition = $this->preview->activeTransition();
        foreach ($this->definition['transitions'] as $index => $edge) {
            $curve = $this->edge($index, $edge, $layout);
            $color = match ($index) {
                $activeTransition => self::PLAYBACK,
                $this->transition => AnimationUi::WARM,
                default => AnimationUi::ACCENT,
            };
            $this->drawEdge($context, $curve, $color);
            [[$left, $top, $labelWidth, $labelHeight], $label] = $this->edgeLabel($edge, $curve);
            AnimationUi::rect($context, $left, $top, $labelWidth, $labelHeight, AnimationUi::BODY, 3);
            AnimationUi::text($context, $label, $left + 4, $top + 2, $labelWidth - 8, $color);
        }
        if ($this->connecting !== null) {
            [$startX, $startY] = $this->port($this->nodeBox($this->connecting, $layout), output: true);
            $this->drawEdge($context, [[$startX, $startY], [$startX + 55, $startY],
                [$this->cursorX - 55, $this->cursorY], [$this->cursorX, $this->cursorY]], AnimationUi::WARM);
        }
        $names = array_keys($this->definition['states']);
        $playingState = $this->preview->state();
        foreach ($names as $key) {
            $name = (string) $key;
            $node = $this->nodeBox($name, $layout);
            [$left, $top, $width, $height] = $node;
            $selected = $name === $this->state || $name === $this->connecting;
            if ($name === $playingState) {
                AnimationUi::rect($context, $left - 2, $top - 2, $width + 4, $height + 4, self::PLAYBACK, 7);
            }
            AnimationUi::rect($context, $left, $top, $width, $height, [45, 56, 74, 255], 5);
            AnimationUi::rect($context, $left, $top, $width, $height * 0.44,
                $selected ? [49, 109, 169, 255] : [60, 77, 102, 255], 5);
            AnimationUi::text($context, $name, $left + 8, $top + $height * 0.22 - 5, (int) $width - 16);
            $initial = $name === $this->definition['initial'];
            $label = is_array($this->definition['states'][$name]) ? 'Blend 1D' : $this->definition['states'][$name];
            if ($initial) {
                $label = 'Start / ' . $label;
            }
            AnimationUi::text($context, $label, $left + 9, $top + $height * 0.74 - 5, (int) $width - 18,
                $initial ? AnimationUi::WARM : AnimationUi::MUTED);
            foreach ([false, true] as $output) {
                [$px, $py] = $this->port($node, $output);
                $context->beginPath();
                $context->circle($px, $py, 5);
                $context->fillColori(...($output ? AnimationUi::ACCENT : AnimationUi::MUTED));
                $context->fill();
            }
        }
        if ($names === []) {
            AnimationUi::text($context, 'Choose a player and add a state.', 18, $y + 22, $w - 36, AnimationUi::MUTED);
        }
        $context->restore();
    }

    private function drawEdge(VGContext $context, array $curve, array $color): void
    {
        [$a, $b, $c, $d] = $curve;
        $context->beginPath();
        $context->moveTo(...$a);
        $context->bezierTo(...[...$b, ...$c, ...$d]);
        $context->strokeColori(...$color);
        $context->strokeWidth(2.0);
        $context->stroke();
        $start = self::curvePoint($curve, 0.49);
        $end = self::curvePoint($curve, 0.55);
        $dx = $end[0] - $start[0];
        $dy = $end[1] - $start[1];
        $length = max(0.001, hypot($dx, $dy));
        $dx /= $length;
        $dy /= $length;
        $context->beginPath();
        $context->moveTo(...$end);
        $context->lineTo($end[0] - 10 * $dx - 4 * $dy, $end[1] - 10 * $dy + 4 * $dx);
        $context->lineTo($end[0] - 10 * $dx + 4 * $dy, $end[1] - 10 * $dy - 4 * $dx);
        $context->closePath();
        $context->fillColori(...$color);
        $context->fill();
    }

    private function drawInspector(VGContext $context, array $layout): void
    {
        [$left, $top, $side] = [$layout['canvas'][2], $layout['top'], $layout['side']];
        AnimationUi::rect($context, $left, $top, $side, $layout['bottom'] - $top, AnimationUi::PANEL);
        AnimationUi::rect($context, $left, $top, 1, $layout['bottom'] - $top, AnimationUi::LINE);
        if ($this->transition !== null) {
            $edge = $this->definition['transitions'][$this->transition];
            AnimationUi::text($context, 'Transition', $left + 10, $top + 14, $side - 20, AnimationUi::ACCENT);
            AnimationUi::text($context, $edge['from'] . ' / ' . $edge['to'], $left + 10, $top + 45, $side - 20);
        } elseif ($this->state !== null) {
            $label = is_array($this->selectedState()) ? 'Blend Space 1D' : 'Clip State';
            AnimationUi::text($context, $label, $left + 10, $top + 14, $side - 20, AnimationUi::ACCENT);
        } else {
            AnimationUi::text($context, 'Select a state or transition.', $left + 10, $top + 14, $side - 20, AnimationUi::MUTED);
        }
    }
}
