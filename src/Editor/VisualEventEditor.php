<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Animation\AnimationPlayer;
use GameEngine\Animation\AnimationTree;
use GameEngine\Animation\TweenEase;
use GameEngine\Audio\AudioStreamPlayer;
use GameEngine\Gameplay\VisualRule;
use GameEngine\Input;
use GameEngine\Scene\Area3D;
use GameEngine\Scene\CanvasLayer;
use GameEngine\Scene\Entity;
use GameEngine\Scene\Scene;
use GameEngine\Scene\Skeleton3D;
use GL\VectorGraphics\VGContext;
use InvalidArgumentException;
use RuntimeException;

/** @internal Connects node events to runtime actions using a draft that can be applied or cancelled. */
final class VisualEventEditor
{
    private const ROW = 54;
    /** @var list<VisualRule> */
    private array $rules;
    private ?int $editing = null;
    private array $draft = [];
    private AnimationChoice|TextDialog|null $dialog = null;
    private int $first = 0;

    /** @param list<string> $scenes @param list<string> $inputs @param Closure(list<VisualRule>): void $apply */
    public function __construct(
        private readonly Scene $scene,
        private readonly Entity $owner,
        private readonly array $scenes,
        private readonly array $inputs,
        private readonly Closure $apply,
    ) {
        $this->rules = $owner->visualRules();
    }

    public function update(Input $input, int $width, int $height): bool
    {
        if ($this->dialog !== null) {
            $dialog = $this->dialog;
            if ($dialog->update($input, $width, $height) && $this->dialog === $dialog) {
                $this->dialog = null;
            }
            return false;
        }
        if (!$input->isFocused()) {
            return false;
        }
        if ($input->wasPressed(GLFW_KEY_ESCAPE)) {
            return true;
        }
        $panel = $this->panel($width, $height);
        $this->first = max(0, min($this->first - (int) round($input->scrollY()), count($this->rules) - $panel[3]));
        foreach ($input->mousePresses(GLFW_MOUSE_BUTTON_LEFT) as [$x, $y]) {
            foreach ($this->buttons($panel) as [$bounds, , $action]) {
                if (!AnimationUi::hit($bounds, $x, $y)) {
                    continue;
                }
                if ($action === 'apply') {
                    ($this->apply)($this->rules);
                    return true;
                }
                if ($action === 'cancel') {
                    return true;
                }
                $this->begin();
                return false;
            }
            foreach ($this->rows($panel) as $index => [$row, $remove]) {
                if (AnimationUi::hit($remove, $x, $y)) {
                    array_splice($this->rules, $index, 1);
                    return false;
                }
                if (AnimationUi::hit($row, $x, $y)) {
                    $this->begin($index);
                    return false;
                }
            }
        }
        return false;
    }

    private function begin(?int $index = null): void
    {
        $this->editing = $index;
        $this->draft = $index === null ? [] : $this->rules[$index]->record();
        $this->dialog = new AnimationChoice('Choose an Event', VisualRule::EVENTS, $this->chooseEvent(...));
    }

    private function chooseEvent(string $event): void
    {
        $previous = $this->draft['event'] ?? null;
        $when = $previous === $event ? $this->draft['when'] : '';
        $this->draft['event'] = $event;
        $this->draft['signalFilter'] = null;
        $next = function (string $value) use ($event): void {
            $this->draft['when'] = $value;
            $actions = [];
            foreach (VisualRule::ACTIONS as $key => [$label]) {
                if (($key !== 'retarget' || $this->owner instanceof Skeleton3D)
                    && ($event !== 'frame' || in_array($key, VisualRule::CONTINUOUS_ACTIONS, true))) {
                    $actions[$key] = $label;
                }
            }
            $this->dialog = new AnimationChoice('Choose an Action', $actions, $this->chooseAction(...));
        };
        match ($event) {
            'input' => $this->pickName('Choose an Input Action', $this->inputs, $next),
            'signal' => $this->chooseSignal($when, $next),
            'timer' => $this->dialog = AnimationUi::numericField('Timer Interval', 'Seconds between actions', $when === '' ? 1.0 : (float) $when,
                static function (float $seconds) use ($next): void {
                    if ($seconds <= 0.0 || $seconds > 3.4e38) {
                        throw new RuntimeException('Enter a positive interval in seconds.');
                    }
                    $next((string) $seconds);
                }),
            default => $next(''),
        };
    }

    /** @param Closure(string): void $next */
    private function chooseSignal(string $previous, Closure $next): void
    {
        $options = [
            ['Custom Signal', '', null],
            ['Position Tween Finished', 'tween_finished', 'position'],
            ['Rotation Tween Finished', 'tween_finished', 'rotation'],
            ['Scale Tween Finished', 'tween_finished', 'scale'],
        ];
        foreach (match (true) {
            $this->owner instanceof Area3D => [Area3D::BODY_ENTERED, Area3D::BODY_EXITED],
            $this->owner instanceof AudioStreamPlayer => ['finished'],
            $this->owner instanceof AnimationPlayer => ['animation_finished'],
            $this->owner instanceof AnimationTree => ['state_changed'],
            default => [],
        } as $signal) {
            $options[] = [ucwords(str_replace('_', ' ', $signal)), $signal, null];
        }
        if ($this->owner instanceof CanvasLayer) {
            foreach ($this->owner->definition()['widgets'] as $widget) {
                $signal = match ($widget['type']) {
                    'Button' => 'pressed',
                    'Slider', 'Check Box' => 'changed',
                    default => null,
                };
                if ($signal !== null) {
                    $options[] = [$widget['name'] . ' / ' . ucfirst($signal), $signal, $widget['name']];
                }
            }
        }
        $this->dialog = new AnimationChoice('Choose a Node Signal', array_column($options, 0),
            function (string $id) use ($options, $previous, $next): void {
                [, $signal, $filter] = $options[(int) $id];
                $this->draft['signalFilter'] = $filter;
                if ($signal !== '') {
                    $next($signal);
                    return;
                }
                $this->dialog = new TextDialog('Node Signal', 'Signal name emitted by this node', 'Next', static function (string $name) use ($next): void {
                    if (trim($name) === '') {
                        throw new RuntimeException('Enter a signal name.');
                    }
                    $next($name);
                }, path: $previous);
            });
    }

    private function chooseAction(string $action): void
    {
        if (($this->draft['action'] ?? null) !== $action) {
            unset($this->draft['value'], $this->draft['duration'], $this->draft['ease']);
        }
        $this->draft['action'] = $action;
        [, $type] = VisualRule::ACTIONS[$action];
        if ($type === null) {
            $this->chooseValue(null);
            return;
        }
        $choices = [];
        foreach ($this->scene->tree() as [$node]) {
            if (!$node instanceof $type || ($action === 'retarget' && $node === $this->owner)) {
                continue;
            }
            if (($path = $this->scene->pathTo($node, $this->owner)) !== null) {
                $choices[$path] = $node === $this->owner ? 'This Node / ' . $node->name : $node->name . ' / ' . $path;
            }
        }
        if ($choices === []) {
            throw new RuntimeException('Add a compatible target node first.');
        }
        $this->dialog = new AnimationChoice('Choose a Target Node', $choices, $this->chooseValue(...));
    }

    private function chooseValue(?string $path): void
    {
        $this->draft['target'] = $path;
        $node = $path === null ? null : $this->scene->findNode($path, $this->owner);
        [$title, , $format] = VisualRule::ACTIONS[$this->draft['action']];
        $value = $this->draft['value'] ?? '';
        $submit = function (string $input) use ($format): void {
            $this->draft['value'] = $input;
            if ($format !== 'tween') {
                $this->saveRule();
                return;
            }
            $this->validRule();
            $this->dialog = AnimationUi::numericField('Tween Duration', 'Seconds. Use 0 for an immediate change.',
                $this->draft['duration'] ?? 0.5, function (float $seconds): void {
                    if ($seconds < 0.0) {
                        throw new RuntimeException('Use a nonnegative duration.');
                    }
                    $this->draft['duration'] = $seconds;
                    if ($seconds === 0.0) {
                        $this->saveRule();
                        return;
                    }
                    $this->dialog = new AnimationChoice('Choose Tween Easing', [
                        'Linear' => 'Linear', 'EaseIn' => 'Ease In', 'EaseOut' => 'Ease Out', 'EaseInOut' => 'Ease In and Out',
                    ], function (string $ease): void {
                        $this->draft['ease'] = $ease;
                        $this->saveRule();
                    });
                });
        };
        match ($format) {
            null => $submit(''),
            'clip' => $this->pickName('Choose an Animation Clip', array_keys($node->definition()['clips']), $submit),
            'state' => $this->pickName('Choose an Animation State', array_keys($node->definition()['states']), $submit),
            'scene' => $this->pickName('Choose a Scene', $this->scenes, $submit),
            default => $this->dialog = new TextDialog($title, match ($format) {
                'vector', 'tween' => $this->draft['event'] === 'frame' ? 'X, Y and Z per second' : 'X, Y and Z values',
                'bones' => 'Source=Target pairs. Blank matches names.',
                'group' => 'Group name, signal name',
                'number' => $this->draft['action'] === 'toggle-light' ? 'Light energy while on' : 'Enter a number',
                default => 'Enter the text or event name',
            }, $format === 'tween' ? 'Next' : 'Apply', $submit, path: $value),
        };
    }

    private function pickName(string $title, array $names, Closure $choose): void
    {
        if ($names === []) {
            throw new RuntimeException('No choices available. Add the required resource first.');
        }
        $names = array_map(strval(...), $names);
        $this->dialog = new AnimationChoice($title, array_combine($names, $names), $choose);
    }

    private function validRule(): VisualRule
    {
        try {
            return VisualRule::fromRecord($this->draft);
        } catch (InvalidArgumentException $error) {
            throw new RuntimeException($error->getMessage(), previous: $error);
        }
    }

    private function saveRule(): void
    {
        $index = $this->editing ?? count($this->rules);
        $this->rules[$index] = $this->validRule();
        $this->first = $index;
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        [$x, $y, $w, $count] = $panel = $this->panel($width, $height);
        AnimationUi::rect($context, 0, 0, $width, $height, [3, 6, 11, 164]);
        AnimationUi::rect($context, $x, $y, $w, 104 + $count * self::ROW, AnimationUi::PANEL, 6);
        AnimationUi::text($context, 'Visual Events / ' . $this->owner->name, $x + 14, $y + 20, $w - 129);
        if ($this->rules === []) {
            AnimationUi::text($context, 'Add a rule to connect an event to an action.', $x + 14, $y + 61, $w - 28, AnimationUi::MUTED);
        }
        foreach ($this->rows($panel) as $index => [[$left, $top, $rw, $rh], $remove]) {
            $rule = $this->rules[$index];
            AnimationUi::rect($context, $left, $top, $rw, $rh, AnimationUi::BODY, 4);
            $event = VisualRule::EVENTS[$rule->event] . ($rule->when === '' ? '' : ' / ' . ($rule->signalFilter ?? $rule->when));
            $target = $rule->target === null ? null : $this->scene->findNode($rule->target, $this->owner);
            $action = VisualRule::ACTIONS[$rule->action][0];
            $details = array_filter([$target?->name ?? $rule->target ?? '', $rule->value,
                $rule->duration > 0.0 ? AnimationUi::number($rule->duration) . ' s' : ''], static fn (string $part): bool => $part !== '');
            AnimationUi::text($context, $event, $left + 9, $top + 10, $rw - 18, AnimationUi::MUTED);
            AnimationUi::text($context, implode(' / ', [$action, ...$details]), $left + 9, $top + 29, $rw - 18);
            AnimationUi::button($context, $remove, 'Remove');
        }
        foreach ($this->buttons($panel) as [$bounds, $label, $action]) {
            AnimationUi::button($context, $bounds, $label, $action === 'apply');
        }
        $this->dialog?->draw($context, $width, $height);
    }

    private function panel(int $width, int $height): array
    {
        $w = min(720, max(1, $width - 24));
        $rows = max(1, min(max(3, count($this->rules)), intdiv(max(0, $height - 128), self::ROW)));
        return [intdiv($width - $w, 2), max(0, intdiv($height - 104 - $rows * self::ROW, 2)), $w, $rows];
    }

    private function buttons(array $panel): array
    {
        [$x, $y, $w, $rows] = $panel;
        $bottom = $y + 62 + $rows * self::ROW;
        return [
            [[$x + $w - 108, $y + 12, 94, 26], '+ Rule', 'add'],
            [[$x + $w - 164, $bottom, 72, 28], 'Apply', 'apply'],
            [[$x + $w - 86, $bottom, 72, 28], 'Cancel', 'cancel'],
        ];
    }

    private function rows(array $panel): iterable
    {
        [$x, $y, $w, $rows] = $panel;
        $first = max(0, min($this->first, count($this->rules) - $rows));
        for ($i = $first; $i < min($first + $rows, count($this->rules)); ++$i) {
            $top = $y + 49 + ($i - $first) * self::ROW;
            yield $i => [[$x + 14, $top, max(1, $w - 116), 48], [$x + $w - 98, $top + 11, 84, 26]];
        }
    }
}
