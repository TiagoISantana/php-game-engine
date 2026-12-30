<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Audio\AudioBuses;
use GameEngine\Input;
use GL\VectorGraphics\VGContext;
use RuntimeException;

/** @internal Edits a draft of the project's audio mixer. */
final class AudioBusEditor
{
    private const ROW = 67;
    private readonly AudioBuses $draft;
    private TextDialog|AnimationChoice|null $dialog = null;
    private int $first = 0;
    private string $error = '';

    /** @param Closure(AudioBuses): void $apply */
    public function __construct(AudioBuses $buses, private readonly Closure $apply)
    {
        $this->draft = clone $buses;
    }

    public function update(Input $input, int $width, int $height): bool
    {
        if ($this->dialog !== null) {
            if ($this->dialog->update($input, $width, $height)) {
                $this->dialog = null;
            }
            return false;
        }
        if (!$input->isFocused()) {
            return false;
        }
        $panel = $this->panel($width, $height);
        $count = count($this->draft->definition());
        $this->first = max(0, min($this->first - (int) round($input->scrollY()), $count - $panel[3]));
        if ($input->wasPressed(GLFW_KEY_ESCAPE)) {
            return true;
        }
        foreach ($input->mousePresses(GLFW_MOUSE_BUTTON_LEFT) as [$x, $y]) {
            foreach ($this->buttons($panel) as [$bounds, , , $action, $name]) {
                if (!AnimationUi::hit($bounds, $x, $y)) {
                    continue;
                }
                if ($action === 'apply') {
                    ($this->apply)($this->draft);
                    return true;
                }
                if ($action === 'cancel') {
                    return true;
                }
                $this->error = '';
                try {
                    $this->edit($action, $name);
                } catch (RuntimeException $error) {
                    $this->error = $error->getMessage();
                }
                return false;
            }
        }
        return false;
    }

    private function edit(string $action, ?string $name): void
    {
        if ($action === 'add') {
            $this->dialog = new TextDialog('New Audio Bus', 'Enter a name for the mixer channel', 'Add', function (string $name): void {
                $this->draft->add($name);
                $this->first = count($this->draft->definition()) - 1;
            }, placeholder: 'Example Music');
            return;
        }
        $buses = $this->draft->definition();
        $settings = $buses[$name];
        switch ($action) {
            case 'volume':
                $this->dialog = AnimationUi::numericField($name . ' Volume', 'Level in dB from -80 to 12', $settings['volumeDb'],
                    fn (float $level) => $this->draft->setVolumeDb($name, $level));
                break;
            case 'send':
                $labels = array_combine(array_keys($buses), array_keys($buses));
                unset($labels[$name]);
                $this->dialog = new AnimationChoice('Send ' . $name . ' To', $labels,
                    fn (string $target) => $this->draft->route($name, $target), current: $settings['send']);
                break;
            case 'mute':
                $this->draft->mute($name, !$settings['mute']);
                break;
            case 'solo':
                $this->draft->solo($name, !$settings['solo']);
                break;
            case 'remove':
                $this->draft->remove($name);
                break;
        }
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        [$left, $top, $panelWidth, $rows] = $panel = $this->panel($width, $height);
        AnimationUi::rect($context, 0, 0, $width, $height, [3, 6, 11, 164]);
        AnimationUi::rect($context, $left, $top, $panelWidth, 114 + $rows * self::ROW, AnimationUi::PANEL, 6);
        AnimationUi::text($context, 'Audio Buses', $left + 14, $top + 17, $panelWidth - 28);
        $buses = array_slice($this->draft->definition(), $this->first, $rows, true);
        $y = $top + 72;
        foreach ($buses as $name => $settings) {
            AnimationUi::rect($context, $left + 12, $y, $panelWidth - 24, self::ROW - 5, AnimationUi::BODY, 4);
            AnimationUi::text($context, $name, $left + 20, $y + 10, intdiv($panelWidth, 2) - 26);
            if ($settings['send'] === null) {
                AnimationUi::text($context, 'Output', $left + intdiv($panelWidth, 2) + 8, $y + 10, intdiv($panelWidth, 2) - 30, AnimationUi::MUTED);
            }
            $y += self::ROW;
        }
        foreach ($this->buttons($panel) as [$bounds, $label, $active]) {
            AnimationUi::button($context, $bounds, $label, $active);
        }
        $footer = $this->error !== '' ? $this->error : 'Assign buses from the AudioStreamPlayer Inspector.';
        AnimationUi::text($context, $footer, $left + 14, $top + 86 + $rows * self::ROW, $panelWidth - 28,
            $this->error !== '' ? AnimationUi::WARM : AnimationUi::MUTED);
        $this->dialog?->draw($context, $width, $height);
    }

    /** @return array{int, int, int, int} */
    private function panel(int $width, int $height): array
    {
        $w = min(640, max(224, $width - 24));
        $rows = max(1, min(count($this->draft->definition()), intdiv(max(0, $height - 138), self::ROW)));
        return [max(0, intdiv($width - $w, 2)), max(8, intdiv($height - 114 - $rows * self::ROW, 2)), $w, $rows];
    }

    /** @return list<array{array, string, bool, string, ?string}> */
    private function buttons(array $panel): array
    {
        [$left, $top, $width, $rows] = $panel;
        $buttons = [
            [[$left + 12, $top + 39, 66, 26], '+ Bus', false, 'add', null],
            [[$left + $width - 140, $top + 39, 60, 26], 'Apply', true, 'apply', null],
            [[$left + $width - 74, $top + 39, 62, 26], 'Cancel', false, 'cancel', null],
        ];
        $y = $top + 72;
        foreach (array_slice($this->draft->definition(), $this->first, $rows, true) as $name => $settings) {
            $x = $left + 15;
            $buttons[] = [[$x, $y + 33, 67, 23], AnimationUi::number($settings['volumeDb']) . ' dB', false, 'volume', $name];
            $buttons[] = [[$x + 70, $y + 33, 48, 23], 'Mute', $settings['mute'], 'mute', $name];
            $buttons[] = [[$x + 121, $y + 33, 48, 23], 'Solo', $settings['solo'], 'solo', $name];
            if ($settings['send'] !== null) {
                $middle = intdiv($width, 2);
                $buttons[] = [[$left + $middle, $y + 5, $width - $middle - 20, 24], 'Send ' . $settings['send'], false, 'send', $name];
                $removeWidth = $width >= 280 ? 68 : 26;
                $buttons[] = [[$left + $width - $removeWidth - 15, $y + 33, $removeWidth, 23],
                    $removeWidth > 26 ? 'Remove' : 'X', false, 'remove', $name];
            }
            $y += self::ROW;
        }
        return $buttons;
    }
}
