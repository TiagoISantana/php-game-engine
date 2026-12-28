<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Animation\AnimationClip;
use GameEngine\Animation\AnimationPlayer;
use GameEngine\Input;
use GameEngine\Rendering\ViewportBounds;
use GameEngine\Rendering\ViewportProjection;
use GameEngine\Scene\Scene;
use GameEngine\Scene\TransformSnapshot;
use GL\VectorGraphics\VGContext;
use InvalidArgumentException;
use RuntimeException;
use SplObjectStorage;

/** @internal Visual keyframe authoring with an isolated scene preview. */
final class AnimationTimeline
{
    private const HEADER = 44;
    private const RULER = 24;
    private const ROW = 32;
    private const FOOTER = 64;
    private const PROPERTIES = ['position' => 'Position', 'rotation' => 'Rotation', 'scale' => 'Scale'];

    private array $definition;
    /** @var array<string, ?string> Current name to original name. */
    private array $originalNames = [];
    private readonly AnimationHistory $history;
    private readonly FlyCamera $camera;
    /** @var SplObjectStorage<\GameEngine\Scene\Entity, TransformSnapshot> */
    private readonly SplObjectStorage $poses;
    private ?string $clipName;
    private int $track = 0;
    private ?int $key = null;
    private float $time = 0.0;
    private float $zoom = 1.0;
    private float $start = 0.0;
    private int $firstTrack = 0;
    private bool $playing = false;
    private bool $snap = true;
    private ?array $drag = null;
    private TextDialog|AnimationChoice|null $dialog = null;
    private string $message = '';
    private bool $previewDirty = true;

    /** @param Closure(array, array): void $apply Receives the definition and original-to-current clip name map. */
    public function __construct(
        public readonly Scene $scene,
        private readonly AnimationPlayer $player,
        private readonly Closure $apply,
    ) {
        $this->definition = $player->definition();
        foreach (array_keys($this->definition['clips']) as $name) {
            $this->originalNames[$name] = (string) $name;
        }
        $first = array_key_first($this->definition['clips']);
        $this->clipName = $this->definition['autoplay'] ?? ($first === null ? null : (string) $first);
        $this->history = new AnimationHistory();
        $this->camera = new FlyCamera();
        $this->poses = new SplObjectStorage();
        $this->refreshPreview();
        if ($player->parent() !== null) {
            $this->framePreview();
        }
    }

    public function viewport(array $window): ViewportProjection
    {
        [$width, $height] = $window;
        $bounds = new ViewportBounds(0, self::HEADER, $width, max(1, $this->split($width, $height) - self::HEADER), $window);
        return ViewportProjection::perspective($this->scene, $bounds);
    }

    public function update(Input $input, float $delta, int $width, int $height): bool
    {
        if ($this->dialog !== null) {
            $dialog = $this->dialog;
            if ($dialog->update($input, $width, $height) && $this->dialog === $dialog) {
                $this->dialog = null;
            }
            $this->refreshPreview();
            return false;
        }
        if (!$input->isFocused()) {
            $this->finishDrag();
            return false;
        }
        $layout = $this->layout($width, $height);
        [$cursorX, $cursorY] = $input->cursorPosition();
        $this->scroll($input, $delta, $cursorX, $cursorY, $layout, $width);

        foreach ($input->events() as $event) {
            if (isset($event['key'])) {
                if ($this->keyPress($event['key'], $event['modifiers'])) {
                    return true;
                }
            } elseif (($event['button'] ?? null) === GLFW_MOUSE_BUTTON_LEFT) {
                if ($event['action'] === GLFW_PRESS && $this->press($event['x'], $event['y'], $layout, $width, $height)) {
                    return true;
                }
                if ($event['action'] === GLFW_RELEASE && $this->drag !== null) {
                    $this->dragTo($event['x'], $event['y'], $layout);
                    $this->finishDrag();
                }
            }
            if ($this->dialog !== null) {
                break;
            }
        }
        if ($this->drag !== null && $input->isMouseDown(GLFW_MOUSE_BUTTON_LEFT)) {
            $this->dragTo($cursorX, $cursorY, $layout);
        }
        if ($this->playing && ($clip = $this->clip()) !== null) {
            $next = $this->time + max(0.0, $delta);
            if ($next >= $clip['duration']) {
                $next = $clip['loop'] ? fmod($next, $clip['duration']) : $clip['duration'];
                $this->playing = $clip['loop'];
            }
            $this->seek($next, deselect: true);
        }
        $this->refreshPreview();
        return false;
    }

    private function keyPress(int $key, int $mods): bool
    {
        $this->finishDrag();
        $command = ($mods & (GLFW_MOD_SUPER | GLFW_MOD_CONTROL)) !== 0;
        if ($command && $key === GLFW_KEY_S) {
            return $this->save();
        }
        if ($command && $key === GLFW_KEY_Z) {
            $state = $this->history->step($this->state(), ($mods & GLFW_MOD_SHIFT) !== 0);
            if ($state !== null) {
                $this->message = '';
                [$this->definition, $this->originalNames, $name] = $state;
                $this->selectClip($name);
            }
        } elseif ($key === GLFW_KEY_ESCAPE) {
            if ($this->playing) {
                $this->playing = false;
            } else {
                $this->message = 'Use Apply to keep edits or Cancel to close.';
            }
        } elseif ($key === GLFW_KEY_SPACE) {
            $this->togglePlayback();
        } elseif ($key === GLFW_KEY_DELETE || $key === GLFW_KEY_BACKSPACE) {
            $this->deleteKey();
        }
        return false;
    }

    private function press(float $x, float $y, array $layout, int $width, int $height): bool
    {
        $this->message = '';
        foreach ($this->buttons($layout, $width) as $action => $bounds) {
            if (AnimationUi::hit($bounds, $x, $y)) {
                return $this->action($action);
            }
        }
        foreach ($this->fields($width, $height) as $field => $bounds) {
            if (AnimationUi::hit($bounds, $x, $y)) {
                if ($field === 'Target') {
                    $this->chooseTrack(retarget: true);
                } else {
                    $this->editKeyField($field);
                }
                return false;
            }
        }
        if ($y >= self::HEADER && $y < $layout['top']) {
            $this->drag = ['kind' => 'look', 'x' => $x, 'y' => $y];
            return false;
        }
        $clip = $this->clip();
        if ($clip === null || $y < $layout['ruler'] || $y >= $layout['bottom']) {
            return false;
        }
        $this->playing = false;
        if ($y >= $layout['lanes']) {
            $index = $this->firstTrack + (int) floor(($y - $layout['lanes']) / self::ROW);
            if (isset($clip['tracks'][$index])) {
                $this->track = $index;
                $this->key = null;
                $rowY = $layout['lanes'] + ($index - $this->firstTrack) * self::ROW;
                if (AnimationUi::hit([$layout['left'] - 30, $rowY + 5, 24, 22], $x, $y)) {
                    $this->deleteTrack();
                    return false;
                }
                if ($x >= $layout['left']) {
                    foreach ($clip['tracks'][$index]['keys'] as $key => [$time]) {
                        if (abs($x - $this->xAt($time, $layout)) <= 7 && abs($y - $rowY - self::ROW / 2) <= 11) {
                            $this->key = $key;
                            $this->seek($time);
                            $this->drag = ['kind' => 'key', 'track' => $index, 'index' => $key, 'keys' => $clip['tracks'][$index]['keys'],
                                'x' => $x, 'before' => $this->state()];
                            return false;
                        }
                    }
                }
            }
        }
        if ($x >= $layout['left']) {
            $this->drag = ['kind' => 'scrub'];
            $this->seek($this->timeAt($x, $layout), deselect: true);
        }
        return false;
    }

    private function dragTo(float $x, float $y, array $layout): void
    {
        $drag = $this->drag;
        if ($drag['kind'] === 'look') {
            $this->camera->look($this->scene, $x - $drag['x'], $y - $drag['y']);
            $this->drag['x'] = $x;
            $this->drag['y'] = $y;
        } elseif ($drag['kind'] === 'scrub') {
            $this->seek($this->timeAt($x, $layout), deselect: true);
        } elseif (abs($x - $drag['x']) >= 2 || $this->keyTime() != $drag['keys'][$drag['index']][0]) {
            $original = $drag['keys'][$drag['index']][0];
            $shift = ($x - $drag['x']) * $this->span() / $layout['span'];
            $this->moveKey($drag['track'], $drag['index'], $drag['keys'], $this->snapTime($original + $shift));
        }
    }

    private function finishDrag(): void
    {
        if (($this->drag['kind'] ?? null) === 'key') {
            $this->history->record($this->drag['before'], $this->state());
        }
        $this->drag = null;
    }

    private function scroll(Input $input, float $delta, float $x, float $y, array $layout, int $width): void
    {
        $wheel = $input->scrollY();
        if ($y >= self::HEADER && $y < $layout['top']) {
            $this->camera->move($this->scene, $input, $delta, $wheel, keyboard: false);
        } elseif ($wheel !== 0.0 && $this->clip() !== null && $y >= $layout['ruler'] && $y < $layout['bottom']) {
            if ($y < $layout['lanes'] && $x >= $layout['left'] && $x < $width) {
                $fraction = max(0.0, min(1.0, ($x - $layout['left']) / $layout['span']));
                $time = $this->start + $fraction * $this->span();
                if ($input->isDown(GLFW_KEY_LEFT_SHIFT) || $input->isDown(GLFW_KEY_RIGHT_SHIFT)) {
                    $this->start -= $wheel * $this->span() * 0.15;
                } else {
                    $this->zoom = min(256.0, max(1.0, $this->zoom * (1.22 ** max(-12.0, min(12.0, $wheel)))));
                    $this->start = $time - $fraction * $this->span();
                }
                $this->clampRange();
            } else {
                $rows = max(1, (int) ceil(($layout['bottom'] - $layout['lanes']) / self::ROW));
                $this->firstTrack = max(0, min($this->firstTrack - (int) round($wheel * 2), count($this->clip()['tracks']) - $rows));
            }
        }
    }

    private function action(string $action): bool
    {
        if ($action === 'apply') {
            return $this->save();
        }
        if ($action === 'cancel') {
            return true;
        }
        if ($action === 'new') {
            $this->nameClip('new');
        } elseif ($action === 'clips') {
            $this->chooseClip();
        } elseif ($this->clip() !== null) {
            $before = $this->state();
            match ($action) {
                'manage' => $this->manageClip(),
                'play' => $this->togglePlayback(),
                'start' => $this->seek(0.0, deselect: true),
                'length' => $this->editLength(),
                'loop' => $this->definition['clips'][$this->clipName]['loop'] = !$this->clip()['loop'],
                'autoplay' => $this->definition['autoplay'] = $this->definition['autoplay'] === $this->clipName ? null : $this->clipName,
                'snap' => $this->snap = !$this->snap,
                'track' => $this->chooseTrack(),
                'key' => $this->captureKey(),
                'frame' => $this->framePreview(),
                default => null,
            };
            $this->history->record($before, $this->state());
        }
        return false;
    }

    private function chooseClip(): void
    {
        $labels = [];
        foreach (array_keys($this->definition['clips']) as $name) {
            $labels[$name] = (string) $name;
        }
        $this->playing = false;
        $this->dialog = new AnimationChoice('Select Clip', $labels, fn (string $name) => $this->selectClip($name));
    }

    private function manageClip(): void
    {
        $this->playing = false;
        $this->dialog = new AnimationChoice('Manage Clip', ['rename' => 'Rename', 'duplicate' => 'Duplicate', 'delete' => 'Delete'],
            fn (string $command) => $command === 'delete' ? $this->deleteClip() : $this->nameClip($command));
    }

    private function nameClip(string $mode): void
    {
        $this->playing = false;
        $old = $this->clipName;
        $base = $mode === 'duplicate' ? $old . ' Copy' : 'Animation';
        $name = $base;
        for ($number = 2; isset($this->definition['clips'][$name]); ++$number) {
            $name = $base . ' ' . $number;
        }
        $title = match ($mode) {
            'rename' => 'Rename Clip',
            'duplicate' => 'Duplicate Clip',
            default => 'New Clip',
        };
        $this->dialog = new TextDialog($title, 'Animation name', 'Apply', function (string $name) use ($mode, $old): void {
            if ($mode === 'rename' && $name === $old) {
                return;
            }
            if ($name === '' || isset($this->definition['clips'][$name])) {
                throw new RuntimeException('Enter a unique clip name.');
            }
            $before = $this->state();
            $clip = $mode === 'new' ? ['duration' => 1.0, 'loop' => false, 'tracks' => []] : $this->definition['clips'][$old];
            $this->definition['clips'][$name] = $clip;
            $this->originalNames[$name] = $mode === 'rename' ? $this->originalNames[$old] : null;
            if ($mode === 'rename') {
                unset($this->definition['clips'][$old], $this->originalNames[$old]);
                if ($this->definition['autoplay'] === $old) {
                    $this->definition['autoplay'] = $name;
                }
            }
            $this->selectClip($name);
            $this->history->record($before, $this->state());
        }, path: $mode === 'rename' ? $old : $name, placeholder: 'Clip name');
    }

    private function deleteClip(): void
    {
        $before = $this->state();
        if ($this->definition['autoplay'] === $this->clipName) {
            $this->definition['autoplay'] = null;
        }
        unset($this->definition['clips'][$this->clipName], $this->originalNames[$this->clipName]);
        $first = array_key_first($this->definition['clips']);
        $this->selectClip($first === null ? null : (string) $first);
        $this->history->record($before, $this->state());
    }

    private function selectClip(?string $name): void
    {
        $this->clipName = $name;
        $this->track = $this->firstTrack = 0;
        $this->key = null;
        $this->time = $this->start = 0.0;
        $this->zoom = 1.0;
        $this->playing = false;
        $this->previewDirty = true;
    }

    private function togglePlayback(): void
    {
        if (($clip = $this->clip()) !== null) {
            $this->playing = !$this->playing;
            if ($this->playing && $this->time >= $clip['duration']) {
                $this->seek(0.0, deselect: true);
            }
        }
    }

    private function framePreview(): void
    {
        $path = $this->selectedTrack()['node'] ?? null;
        $root = $this->player->parent() ?? ($path === null ? null : $this->scene->findNode($path));
        if ($root !== null) {
            $this->camera->frame($this->scene, $root);
        }
    }

    private function editLength(): void
    {
        $this->playing = false;
        $this->dialog = AnimationUi::numericField('Clip Length', 'Duration in seconds', $this->clip()['duration'], function (float $length): void {
            if ($length <= 0.0) {
                throw new RuntimeException('Choose a positive duration.');
            }
            foreach ($this->clip()['tracks'] as ['keys' => $keys]) {
                if ($keys[array_key_last($keys)][0] > $length) {
                    throw new RuntimeException('Move or delete keys beyond the new length first.');
                }
            }
            $before = $this->state();
            $this->definition['clips'][$this->clipName]['duration'] = $length;
            $this->seek(min($length, $this->time));
            $this->clampRange();
            $this->history->record($before, $this->state());
        });
    }

    private function chooseTrack(bool $retarget = false): void
    {
        $this->playing = false;
        $labels = $targets = [];
        $properties = $retarget ? array_intersect_key(self::PROPERTIES, [$this->selectedTrack()['property'] => true]) : self::PROPERTIES;
        foreach ($this->scene->tree() as [$node]) {
            if ($node === $this->player || ($path = $this->scene->pathTo($node, $this->player->parent())) === null) {
                continue;
            }
            $display = $this->scene->pathTo($node) ?? $path;
            foreach ($properties as $property => $label) {
                $labels[] = $display . ' / ' . $label;
                $targets[] = [$path, $property];
            }
        }
        $this->dialog = new AnimationChoice($retarget ? 'Choose Track Target' : 'Add Transform Track', $labels, function (string $index) use ($targets, $retarget): void {
            [$path, $property] = $targets[(int) $index];
            foreach ($this->clip()['tracks'] as $i => $track) {
                if ($this->scene->findNode($track['node'], $this->player->parent()) === $this->scene->findNode($path, $this->player->parent())
                    && $track['property'] === $property) {
                    if ($retarget && $i !== $this->track) {
                        throw new RuntimeException('This node already has a track for that property.');
                    }
                    $this->track = $i;
                    if (!$retarget) {
                        $this->key = null;
                        $this->firstTrack = $i;
                    }
                    return;
                }
            }
            $before = $this->state();
            if ($retarget) {
                $this->definition['clips'][$this->clipName]['tracks'][$this->track]['node'] = $path;
                $this->previewDirty = true;
                $this->history->record($before, $this->state());
                return;
            }
            $this->track = count($this->clip()['tracks']);
            $this->key = null;
            $this->firstTrack = $this->track;
            $this->definition['clips'][$this->clipName]['tracks'][] = [
                'node' => $path, 'property' => $property, 'keys' => [[$this->time, $this->sampleValue($path, $property)]],
            ];
            $this->key = 0;
            $this->previewDirty = true;
            $this->history->record($before, $this->state());
        });
    }

    /** @return array{float, float, float} */
    private function sampleValue(string $path, string $property): array
    {
        $node = $this->scene->findNode($path, $this->player->parent());
        if ($node === null) {
            throw new RuntimeException('Track target is missing.');
        }
        $value = $node->{$property};
        return [$value->x, $value->y, $value->z];
    }

    private function captureKey(): void
    {
        if (($track = $this->selectedTrack()) === null) {
            return;
        }
        $this->playing = false;
        try {
            $this->refreshPreview();
            $value = $this->sampleValue($track['node'], $track['property']);
        } catch (RuntimeException $exception) {
            $this->message = $exception->getMessage();
            return;
        }
        $keys = $track['keys'];
        foreach ($keys as $index => [$time]) {
            if ($time == $this->time) {
                $this->key = $index;
                return;
            }
        }
        $keys[] = [$this->time, $value];
        $this->setKeys($this->track, $keys, $this->time);
    }

    private function moveKey(int $track, int $index, array $keys, float $time): bool
    {
        foreach ($keys as $other => [$at]) {
            if ($other !== $index && $at == $time) {
                $this->message = 'A key already exists at this time.';
                return false;
            }
        }
        $keys[$index][0] = $time;
        $this->message = '';
        $this->setKeys($track, $keys, $time);
        $this->seek($time);
        return true;
    }

    private function setKeys(int $track, array $keys, float $selectedTime): void
    {
        usort($keys, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $this->definition['clips'][$this->clipName]['tracks'][$track]['keys'] = $keys;
        foreach ($keys as $i => [$time]) {
            if ($time == $selectedTime) {
                $this->key = $i;
                break;
            }
        }
        $this->previewDirty = true;
    }

    private function editKeyField(string $field): void
    {
        $track = $this->selectedTrack();
        if ($track === null || $this->key === null) {
            return;
        }
        $this->playing = false;
        $index = $this->key;
        [$time, $values] = $track['keys'][$index];
        $axis = ['X' => 0, 'Y' => 1, 'Z' => 2][$field] ?? null;
        $rotation = $track['property'] === 'rotation';
        $value = $axis === null ? $time : ($rotation ? rad2deg($values[$axis]) : $values[$axis]);
        $hint = $axis === null ? 'Time in seconds' : ($rotation ? 'Rotation in degrees' : 'Local transform value');
        $this->dialog = AnimationUi::numericField('Key ' . $field, $hint, $value, function (float $value) use ($axis, $track, $index, $rotation): void {
            $before = $this->state();
            $keys = $track['keys'];
            if ($axis === null) {
                if ($value < 0.0 || $value > $this->clip()['duration']) {
                    throw new RuntimeException('Time must be inside the clip.');
                }
                if (!$this->moveKey($this->track, $index, $keys, $value)) {
                    throw new RuntimeException($this->message);
                }
            } else {
                if (abs($value) > 3.4e38) {
                    throw new RuntimeException('Enter a value within the transform range.');
                }
                $keys[$index][1][$axis] = $rotation ? deg2rad($value) : $value;
                $this->setKeys($this->track, $keys, $keys[$index][0]);
            }
            $this->history->record($before, $this->state());
        });
    }

    private function deleteKey(): void
    {
        $track = $this->selectedTrack();
        if ($track === null || $this->key === null) {
            return;
        }
        if (count($track['keys']) === 1) {
            $this->deleteTrack();
            return;
        }
        $before = $this->state();
        array_splice($this->definition['clips'][$this->clipName]['tracks'][$this->track]['keys'], $this->key, 1);
        $this->key = null;
        $this->previewDirty = true;
        $this->history->record($before, $this->state());
    }

    private function deleteTrack(): void
    {
        $before = $this->state();
        array_splice($this->definition['clips'][$this->clipName]['tracks'], $this->track, 1);
        $this->track = max(0, min($this->track, count($this->clip()['tracks']) - 1));
        $this->firstTrack = min($this->track, $this->firstTrack);
        $this->key = null;
        $this->previewDirty = true;
        $this->history->record($before, $this->state());
    }

    private function refreshPreview(): void
    {
        if (!$this->previewDirty) {
            return;
        }
        $this->previewDirty = false;
        foreach ($this->poses as $node) {
            $this->poses[$node]->applyTo($node);
        }
        $this->poses->removeAll($this->poses);
        $this->scene->effectTime = $this->time;
        $clip = $this->clip();
        if ($clip === null) {
            return;
        }
        $root = $this->player->parent();
        $sample = AnimationClip::fromRecord($clip)->sample($this->time, wrap: false);
        foreach ($sample as [$path]) {
            $node = $this->scene->findNode($path, $root);
            if ($node !== null && !isset($this->poses[$node])) {
                $this->poses[$node] = TransformSnapshot::capture($node);
            }
        }
        AnimationClip::apply($this->scene, $root, $sample);
    }

    private function save(): bool
    {
        $this->finishDrag();
        try {
            $names = [];
            foreach ($this->originalNames as $current => $original) {
                if ($original !== null) {
                    $names[$original] = (string) $current;
                }
            }
            ($this->apply)($this->definition, $names);
            return true;
        } catch (RuntimeException | InvalidArgumentException $exception) {
            $this->message = $exception->getMessage();
            return false;
        }
    }

    private function state(): array
    {
        return [$this->definition, $this->originalNames, $this->clipName];
    }

    private function clip(): ?array
    {
        return $this->definition['clips'][$this->clipName] ?? null;
    }

    private function selectedTrack(): ?array
    {
        return $this->clip()['tracks'][$this->track] ?? null;
    }

    private function keyTime(): ?float
    {
        return $this->key === null ? null : ($this->selectedTrack()['keys'][$this->key][0] ?? null);
    }

    private function seek(float $time, bool $deselect = false): void
    {
        $this->time = $time;
        if ($deselect) {
            $this->key = null;
        }
        $this->previewDirty = true;
    }

    private function split(int $width, int $height): int
    {
        return max(self::HEADER + 1, min((int) round($height * 0.44), $height - 230 - $this->toolBottom($width)));
    }

    private function layout(int $width, int $height): array
    {
        $top = $this->split($width, $height);
        $ruler = $top + $this->toolBottom($width);
        $left = min(246, max(1, $width - 54), max(104, intdiv($width, 3)));
        return ['top' => $top, 'ruler' => $ruler, 'lanes' => $ruler + self::RULER, 'bottom' => max($ruler + self::RULER, $height - self::FOOTER),
            'left' => $left, 'span' => max(1, $width - $left - 16)];
    }

    private function span(): float
    {
        return max(PHP_FLOAT_MIN, ($this->clip()['duration'] ?? 1.0) / $this->zoom);
    }

    private function clampRange(): void
    {
        $this->start = max(0.0, min($this->start, $this->clip()['duration'] - $this->span()));
    }

    private function xAt(float $time, array $layout): float
    {
        return $layout['left'] + ($time - $this->start) / $this->span() * $layout['span'];
    }

    private function timeAt(float $x, array $layout): float
    {
        return $this->snapTime($this->start + ($x - $layout['left']) / $layout['span'] * $this->span());
    }

    private function snapTime(float $time): float
    {
        $duration = $this->clip()['duration'] ?? 0.0;
        if ($time <= 0.0 || $time >= $duration) {
            return max(0.0, min($duration, $time));
        }
        if ($this->snap && $time <= PHP_FLOAT_MAX / AnimationUi::FRAME_RATE) {
            $time = round($time * AnimationUi::FRAME_RATE) / AnimationUi::FRAME_RATE;
        }
        return min($duration, $time);
    }

    private function buttons(array $layout, int $width): array
    {
        $right = max(148, $width - 103);
        $top = $layout['top'];
        return [
            'apply' => [$right - 138, 8, 62, 28], 'cancel' => [$right - 70, 8, 70, 28],
            'clips' => [10, $top + 5, min(235, max(108, $width - 180)), 25],
            'new' => [min(254, max(124, $width - 164)), $top + 5, 65, 25],
            'manage' => [min(325, max(195, $width - 93)), $top + 5, 80, 25],
        ] + $this->toolButtons($width, $top);
    }

    private function toolButtons(int $width, int $top): array
    {
        $widths = ['play' => 56, 'start' => 58, 'length' => 102, 'loop' => 49, 'autoplay' => 82,
            'snap' => 82, 'track' => 76, 'key' => 58, 'frame' => 60];
        $x = 10;
        $y = $top + 36;
        $buttons = [];
        foreach ($widths as $id => $w) {
            if ($x + $w > $width - 8 && $x > 10) {
                $x = 10;
                $y += 29;
            }
            $buttons[$id] = [$x, $y, $w, 25];
            $x += $w + 4;
        }
        return $buttons;
    }

    private function toolBottom(int $width): int
    {
        return $this->toolButtons($width, 0)['frame'][1] + 29;
    }

    private function fields(int $width, int $height): array
    {
        $track = $this->selectedTrack();
        if ($track === null) {
            return [];
        }
        $fields = ['Target' => [10, $height - 34, 72, 25]];
        if ($this->key === null || !isset($track['keys'][$this->key])) {
            return $fields;
        }
        $fieldWidth = max(24, min(112, intdiv($width - 124, 4)));
        foreach (['Time', 'X', 'Y', 'Z'] as $index => $label) {
            $fields[$label] = [90 + $index * ($fieldWidth + 7), $height - 34, $fieldWidth, 25];
        }
        return $fields;
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        $layout = $this->layout($width, $height);
        $clip = $this->clip();
        AnimationUi::rect($context, 0, 0, $width, self::HEADER, AnimationUi::PANEL);
        AnimationUi::text($context, 'Timeline / ' . $this->player->name, 12, 17, max(0, $width - 264));
        AnimationUi::rect($context, 0, $layout['top'], $width, $height - $layout['top'], AnimationUi::PANEL);
        $labels = [
            'apply' => 'Apply', 'cancel' => 'Cancel', 'clips' => $this->clipName ?? 'Select Clip', 'new' => '+ Clip', 'manage' => 'Manage',
            'play' => $this->playing ? 'Pause' : 'Play', 'start' => 'Start', 'length' => 'Len ' . AnimationUi::number($clip['duration'] ?? 0) . 's',
            'loop' => 'Loop', 'autoplay' => 'Autoplay', 'snap' => 'Snap ' . AnimationUi::FRAME_RATE,
            'track' => '+ Track', 'key' => '+ Key', 'frame' => 'Frame',
        ];
        foreach ($this->buttons($layout, $width) as $action => $bounds) {
            $active = match ($action) {
                'apply' => true,
                'play' => $this->playing,
                'loop' => $clip['loop'] ?? false,
                'autoplay' => $clip !== null && $this->definition['autoplay'] === $this->clipName,
                'snap' => $this->snap,
                default => false,
            };
            AnimationUi::button($context, $bounds, $labels[$action], $active, $clip !== null || in_array($action, ['apply', 'cancel', 'new'], true));
        }
        $this->drawTracks($context, $layout, $width);
        $this->drawFooter($context, $width, $height);
        $this->dialog?->draw($context, $width, $height);
    }

    private function drawTracks(VGContext $context, array $layout, int $width): void
    {
        $clip = $this->clip();
        $x = $layout['left'];
        $ruler = $layout['ruler'];
        $bottom = $layout['bottom'];
        AnimationUi::rect($context, 0, $ruler, $width, $bottom - $ruler, AnimationUi::BODY);
        AnimationUi::rect($context, 0, $ruler, $width, self::RULER, [40, 50, 66, 255]);
        AnimationUi::text($context, 'Tracks', 10, $ruler + 7, $x - 18, AnimationUi::MUTED);
        if ($clip === null) {
            AnimationUi::text($context, 'Create a clip to add tracks.', 12, $layout['lanes'] + 16, $width - 24, AnimationUi::MUTED);
            return;
        }
        $context->save();
        $context->scissor($x, $ruler, $width - $x, $bottom - $ruler);
        $step = $this->tickSpacing($this->span() / max(1, (int) floor($layout['span'] / 74)));
        $first = floor($this->start / $step) * $step;
        $end = $this->start + $this->span();
        for ($i = 0; $i < 64; ++$i) {
            $tick = $first + $i * $step;
            if ($tick > $end + $step * 0.001) {
                break;
            }
            $px = $this->xAt($tick, $layout);
            AnimationUi::rect($context, $px, $ruler + 18, 1, $bottom - $ruler - 18, AnimationUi::LINE);
            AnimationUi::text($context, AnimationUi::number($tick), $px + 4, $ruler + 5, 68, AnimationUi::MUTED);
        }
        $context->restore();

        $context->save();
        $context->scissor(0, $layout['lanes'], $width, $bottom - $layout['lanes']);
        foreach (array_slice($clip['tracks'], $this->firstTrack, null, true) as $index => $track) {
            $y = $layout['lanes'] + ($index - $this->firstTrack) * self::ROW;
            if ($y >= $bottom) {
                break;
            }
            $selected = $index === $this->track;
            AnimationUi::rect($context, 0, $y, $x - 1, self::ROW - 1, $selected ? [38, 70, 108, 255] : AnimationUi::PANEL);
            $target = $this->scene->findNode($track['node'], $this->player->parent());
            AnimationUi::text($context, ($target?->name ?? $track['node']) . ' / ' . self::PROPERTIES[$track['property']],
                9, $y + 11, $x - 46, $target === null ? AnimationUi::WARM : AnimationUi::TEXT);
            AnimationUi::button($context, [$x - 30, $y + 5, 24, 22], 'X');
            AnimationUi::rect($context, $x, $y + self::ROW - 1, $width - $x, 1, AnimationUi::LINE);
            foreach ($track['keys'] as $key => [$time]) {
                if ($time >= $this->start && $time <= $end) {
                    $this->diamond($context, $this->xAt($time, $layout), $y + self::ROW / 2, $selected && $key === $this->key);
                }
            }
        }
        if ($clip['tracks'] === []) {
            AnimationUi::text($context, 'Use + Track to key a node transform.', 12, $layout['lanes'] + 16, $width - 24, AnimationUi::MUTED);
        }
        $context->restore();
        if ($this->time >= $this->start && $this->time <= $end) {
            AnimationUi::rect($context, $this->xAt($this->time, $layout), $ruler + 15, 2, $bottom - $ruler - 15, AnimationUi::WARM);
        }
    }

    private function tickSpacing(float $minimum): float
    {
        $power = 10.0 ** floor(log10(max(PHP_FLOAT_MIN, $minimum)));
        $normalized = $minimum / $power;
        $step = $power * ($normalized <= 1.0 ? 1 : ($normalized <= 2.0 ? 2 : ($normalized <= 5.0 ? 5 : 10)));
        return is_finite($step) ? $step : $minimum;
    }

    private function diamond(VGContext $context, float $x, float $y, bool $selected): void
    {
        $context->beginPath();
        $context->moveTo($x, $y - 6);
        $context->lineTo($x + 6, $y);
        $context->lineTo($x, $y + 6);
        $context->lineTo($x - 6, $y);
        $context->closePath();
        $context->fillColori(...($selected ? AnimationUi::WARM : AnimationUi::ACCENT));
        $context->fill();
    }

    private function drawFooter(VGContext $context, int $width, int $height): void
    {
        AnimationUi::rect($context, 0, $height - self::FOOTER, $width, self::FOOTER, AnimationUi::PANEL);
        $track = $this->selectedTrack();
        $status = $this->message !== '' ? $this->message : 'Playhead ' . AnimationUi::number($this->time) . 's';
        if ($this->message === '' && $track !== null) {
            $status .= '   ' . $track['node'] . ' / ' . self::PROPERTIES[$track['property']];
            if ($this->scene->findNode($track['node'], $this->player->parent()) === null) {
                $status .= '   Missing target';
            } elseif ($track['property'] === 'rotation' && $this->key !== null) {
                $status .= '   Degrees';
            }
        }
        AnimationUi::text($context, $status, 10, $height - 54, $width - 20, $this->message === '' ? AnimationUi::MUTED : AnimationUi::WARM);
        $fields = $this->fields($width, $height);
        if (isset($fields['Target'])) {
            AnimationUi::button($context, $fields['Target'], 'Target');
        }
        if (isset($fields['Time'])) {
            [$time, $values] = $track['keys'][$this->key];
            if ($track['property'] === 'rotation') {
                $values = array_map(rad2deg(...), $values);
            }
            foreach (array_combine(['Time', 'X', 'Y', 'Z'], [$time, ...$values]) as $label => $value) {
                AnimationUi::button($context, $fields[$label], $label . ' ' . AnimationUi::number($value));
            }
        }
    }
}
