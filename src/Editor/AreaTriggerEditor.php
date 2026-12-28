<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Animation\AnimationPlayer;
use GameEngine\Input;
use GameEngine\Scene\Area3D;
use GameEngine\Scene\AreaTriggerAction;
use GameEngine\Scene\AreaTriggerConnection;
use GameEngine\Scene\Scene;
use GL\VectorGraphics\VGContext;
use InvalidArgumentException;
use RuntimeException;

/** @internal Edits saved overlap connections on an Area3D. */
final class AreaTriggerEditor
{
    private const ROW = 50;
    /** @var list<AreaTriggerConnection> */
    private array $draft;
    private string $event = Area3D::BODY_ENTERED;
    private int $first = 0;
    private AnimationChoice|TextDialog|null $dialog = null;

    /** @param Closure(list<AreaTriggerConnection>): void $apply */
    public function __construct(private readonly Scene $scene, private readonly Area3D $area, private readonly Closure $apply)
    {
        $this->draft = $area->triggerConnections();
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
        $this->first = max(0, min($this->first - (int) round($input->scrollY()), count($this->connections()) - $panel[3]));
        foreach ($input->mousePresses(GLFW_MOUSE_BUTTON_LEFT) as [$x, $y]) {
            foreach ($this->buttons($panel) as [$bounds, , , $command]) {
                if (AnimationUi::hit($bounds, $x, $y)) {
                    return $this->press($command);
                }
            }
        }
        return false;
    }

    private function press(string|int $command): bool
    {
        if (is_int($command)) {
            array_splice($this->draft, $command, 1);
        } elseif ($command === 'apply') {
            ($this->apply)($this->draft);
            return true;
        } elseif ($command === 'cancel') {
            return true;
        } elseif ($command === 'connect') {
            $labels = [];
            foreach (AreaTriggerAction::cases() as $action) {
                $labels[$action->value] = $action->label();
            }
            $this->dialog = new AnimationChoice('Choose Trigger Action', $labels,
                fn (string $key) => $this->chooseTarget(AreaTriggerAction::from($key)));
        } else {
            $this->event = $command;
            $this->first = 0;
        }
        return false;
    }

    private function chooseTarget(AreaTriggerAction $action): void
    {
        if ($action === AreaTriggerAction::Message) {
            $this->editArgument($action, null, 'Trigger Message', 'Text to show in the game viewport');
            return;
        }
        $targets = [];
        foreach ($this->scene->tree() as [$node]) {
            if ($action->acceptsTarget($node) && ($path = $this->scene->pathTo($node, $this->area)) !== null) {
                $targets[$path] = $node->name . ' / ' . $path;
            }
        }
        if ($targets === []) {
            throw new RuntimeException('Add a compatible target node to the scene first.');
        }
        $this->dialog = new AnimationChoice('Choose Target Node', $targets, function (string $path) use ($action): void {
            if ($action === AreaTriggerAction::Signal) {
                $this->editArgument($action, $path, 'Node Signal', 'Use the name that the PHP listener connects to');
            } elseif ($action === AreaTriggerAction::PlayAnimation) {
                $player = $this->scene->findNode($path, $this->area);
                $names = $player instanceof AnimationPlayer ? array_keys($player->definition()['clips']) : [];
                if ($names === []) {
                    throw new RuntimeException('Add an animation clip to this player first.');
                }
                $this->dialog = new AnimationChoice('Choose Animation Clip', array_combine($names, $names),
                    fn (string $clip) => $this->addConnection($action, $path, $clip));
            } else {
                $this->addConnection($action, $path);
            }
        });
    }

    private function editArgument(AreaTriggerAction $action, ?string $target, string $title, string $prompt): void
    {
        $this->dialog = new TextDialog($title, $prompt, 'Connect',
            fn (string $value) => $this->addConnection($action, $target, $value),
            placeholder: $action === AreaTriggerAction::Message ? 'Example Player entered' : 'Example activated');
    }

    private function addConnection(AreaTriggerAction $action, ?string $target, ?string $argument = null): void
    {
        try {
            $connection = new AreaTriggerConnection($this->event, $action, $target, $argument);
        } catch (InvalidArgumentException $error) {
            throw new RuntimeException($error->getMessage(), previous: $error);
        }
        foreach ($this->draft as $existing) {
            if ($existing->record() === $connection->record()) {
                throw new RuntimeException('This connection already exists.');
            }
        }
        $this->draft[] = $connection;
        $this->first = count($this->connections()) - 1;
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        [$left, $top, $panelWidth, $rows] = $panel = $this->panel($width, $height);
        AnimationUi::rect($context, 0, 0, $width, $height, [3, 6, 11, 164]);
        AnimationUi::rect($context, $left, $top, $panelWidth, 128 + $rows * self::ROW, AnimationUi::PANEL, 6);
        AnimationUi::text($context, 'Trigger Connections / ' . $this->area->name, $left + 14, $top + 17, $panelWidth - 28);
        $y = $top + 76;
        $connections = $this->visible($rows);
        if ($connections === []) {
            AnimationUi::text($context, 'No connections for this event', $left + 18, $y + 14, $panelWidth - 36, AnimationUi::MUTED);
        }
        foreach ($connections as $connection) {
            AnimationUi::rect($context, $left + 12, $y, $panelWidth - 24, self::ROW - 5, AnimationUi::BODY, 4);
            $label = $connection->action->label();
            if ($connection->target !== null) {
                $target = $this->scene->findNode($connection->target, $this->area);
                $label .= ' / ' . ($target?->name ?? ('Missing ' . $connection->target));
            }
            AnimationUi::text($context, $label, $left + 20, $y + 8, $panelWidth - 131);
            if ($connection->argument !== null) {
                AnimationUi::text($context, $connection->argument, $left + 20, $y + 25, $panelWidth - 131, AnimationUi::MUTED);
            }
            $y += self::ROW;
        }
        foreach ($this->buttons($panel) as [$bounds, $label, $active]) {
            AnimationUi::button($context, $bounds, $label, $active);
        }
        $this->dialog?->draw($context, $width, $height);
    }

    /** @return array<int, AreaTriggerConnection> */
    private function connections(): array
    {
        return array_filter($this->draft, fn (AreaTriggerConnection $connection): bool => $connection->event === $this->event);
    }

    /** @return array<int, AreaTriggerConnection> */
    private function visible(int $rows): array
    {
        $connections = $this->connections();
        $first = max(0, min($this->first, count($connections) - $rows));
        return array_slice($connections, $first, $rows, true);
    }

    /** @return array{int, int, int, int} */
    private function panel(int $width, int $height): array
    {
        $w = min(650, max(1, $width - 24));
        $rows = max(1, min(max(3, count($this->connections())), intdiv(max(0, $height - 150), self::ROW)));
        return [intdiv($width - $w, 2), max(0, intdiv($height - 128 - $rows * self::ROW, 2)), $w, $rows];
    }

    /** @return list<array{array{int, int, int, int}, string, bool, string|int}> */
    private function buttons(array $panel): array
    {
        [$left, $top, $width, $rows] = $panel;
        $tabWidth = intdiv($width - 36, 3);
        $y = $top + 39;
        $footer = $top + 88 + $rows * self::ROW;
        $buttons = [
            [[$left + 12, $y, $tabWidth, 26], 'Body Entered', $this->event === Area3D::BODY_ENTERED, Area3D::BODY_ENTERED],
            [[$left + 18 + $tabWidth, $y, $tabWidth, 26], 'Body Exited', $this->event === Area3D::BODY_EXITED, Area3D::BODY_EXITED],
            [[$left + 24 + 2 * $tabWidth, $y, $tabWidth, 26], '+ Connect', false, 'connect'],
            [[$left + $width - 150, $footer, 64, 26], 'Apply', true, 'apply'],
            [[$left + $width - 80, $footer, 68, 26], 'Cancel', false, 'cancel'],
        ];
        $y = $top + 76;
        foreach ($this->visible($rows) as $index => $connection) {
            $buttons[] = [[$left + $width - 104, $y + 8, 88, 26], 'Remove', false, $index];
            $y += self::ROW;
        }
        return $buttons;
    }
}
