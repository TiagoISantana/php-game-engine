<?php

declare(strict_types=1);

namespace GameEngine\Project;

use Closure;
use GameEngine\Animation\AnimationSystem;
use GameEngine\Animation\Tween;
use GameEngine\Animation\TweenEase;
use GameEngine\Audio\AudioBuses;
use GameEngine\Audio\AudioMixer;
use GameEngine\Gameplay\FirstPersonController;
use GameEngine\Gameplay\InputMap;
use GameEngine\Gameplay\VisualEvents;
use GameEngine\Input;
use GameEngine\Physics\PhysicsWorld;
use GameEngine\Rendering\Hud;
use GameEngine\Scene\CanvasLayer;
use GameEngine\Scene\Entity;
use GameEngine\Scene\Scene;
use GameEngine\Scene\SceneComposer;
use GameEngine\Scene\SceneInstance3D;
use GameEngine\UI\Control;
use GameEngine\UI\GameUi;
use GL\Math\Vec3;
use GL\VectorGraphics\VGContext;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WeakMap;

/** A running copy of the project's scenes and their frame callbacks. */
final class ProjectRuntime
{
    /** @internal */
    public const STARTER_SCRIPT = __DIR__ . '/../../templates/game.php';

    /** @var array<string, Scene> */
    private array $scenes = [];
    private Scene $active;
    /** @var (Closure(ProjectRuntime, Input, float): void)|null */
    private readonly ?Closure $updateGame;
    /** @var WeakMap<Entity, array{key: string, update: Closure(Entity, ProjectRuntime, Input, float): void}> */
    private readonly WeakMap $nodeUpdates;
    private readonly string $scriptDirectory;
    private readonly PhysicsWorld $physics;
    private readonly VisualEvents $visualEvents;
    private readonly AudioBuses $audioBuses;
    private readonly AudioMixer $audio;
    private readonly InputMap $inputMap;
    private readonly SceneComposer $sceneResources;
    private readonly ?string $editorStartScene;
    /** @var array<int, Tween> */
    private array $tweens = [];
    /** @var WeakMap<Entity, array<string, Tween>> */
    private WeakMap $visualTweens;
    private ?GameUi $ui = null;
    private ?FirstPersonController $sceneController = null;
    private bool $menuInputActive = false;
    private bool $restoreMouseCapture = false;
    private bool $quitRequested = false;

    /** @param list<array{name: string, scene: Scene}> $scenes */
    public function __construct(
        array $scenes,
        int $startScene,
        ?Project $project = null,
        ?AudioBuses $audioBuses = null,
        ?InputMap $inputMap = null,
        bool $editorPlay = false,
    ) {
        if (!isset($scenes[$startScene])) {
            throw new InvalidArgumentException('Invalid runtime start scene.');
        }
        $this->editorStartScene = $editorPlay ? $scenes[$startScene]['name'] : null;
        $this->nodeUpdates = new WeakMap();
        $this->physics = new PhysicsWorld();
        $this->visualEvents = new VisualEvents();
        $this->scriptDirectory = $project?->directory ?? (getcwd() ?: __DIR__);
        $this->audioBuses = clone ($audioBuses ?? $project?->audioBuses() ?? new AudioBuses());
        $this->audio = new AudioMixer($this->scriptDirectory, $this->audioBuses);
        $this->inputMap = clone ($inputMap ?? $project?->inputMap() ?? new InputMap());
        $this->sceneResources = new SceneComposer($scenes);
        foreach ($scenes as ['name' => $name]) {
            $this->scenes[$name] = $this->sceneResources->materialize($name);
        }
        $this->switchScene($scenes[$startScene]['name']);

        $path = $project?->scriptPath() ?? self::STARTER_SCRIPT;
        $script = null;
        if (is_file($path)) {
            $script = self::requireScript($path);
            if (!is_callable($script)) {
                throw new RuntimeException('game.php must return a frame update callback.');
            }
        }
        $this->updateGame = $script === null ? null : Closure::fromCallable($script);
    }

    public function scene(): Scene
    {
        return $this->active;
    }

    /** Scene selected when Play began in the editor, or null in a standalone run. */
    public function editorStartScene(): ?string
    {
        return $this->editorStartScene;
    }

    public function projectDirectory(): string
    {
        return $this->scriptDirectory;
    }

    public function ui(): GameUi
    {
        return $this->ui ??= new GameUi();
    }

    /** @internal */
    public function hasVisibleOverlay(): bool
    {
        foreach ($this->active->entities() as $node) {
            if ($node instanceof CanvasLayer && $node->visible && ($node->menuInput || $node->controls() !== [])) {
                return true;
            }
        }
        return false;
    }

    /** @internal */
    public function quitRequested(): bool
    {
        return $this->quitRequested;
    }

    public function audioBuses(): AudioBuses
    {
        return $this->audioBuses;
    }

    /** @internal Sync playback with the editor's pause and resume controls. */
    public function setAudioPaused(bool $paused): void
    {
        $this->audio->setPaused($paused);
    }

    /** @internal Release the device promptly when play stops. */
    public function closeAudio(): void
    {
        $this->audio->close();
    }

    /** @internal */
    public function drawUi(VGContext $context, int $width, int $height): void
    {
        $controls = self::overlayControls($this->visibleLayers());
        if ($controls !== [] || $this->ui !== null) {
            $this->ui()->draw($context, $width, $height, $controls, $this->active->overlayTheme);
        }
        if (($error = $this->audio->error()) !== null) {
            Hud::drawEditorNotice($context, 'Audio - ' . $error, $width, 55);
        }
    }

    public function instantiateScene(string $source, string $instanceName, ?Entity $parent = null): SceneInstance3D
    {
        $instance = $this->sceneResources->instantiate($source, $instanceName, $this->active, $parent);
        $this->visualEvents->bind($this->active->subtree($instance));
        return $instance;
    }

    public function switchScene(string $name): void
    {
        $scene = $this->scenes[$name] ?? throw new InvalidArgumentException("Unknown scene: $name");
        if (!isset($this->active) || $scene !== $this->active) {
            $this->audio->leaveScene();
            foreach ($this->tweens as $tween) {
                $tween->cancel();
            }
            $this->tweens = [];
            $this->visualTweens = new WeakMap();
            $this->active = $scene;
            $controls = $scene->firstPerson;
            $this->sceneController = $controls?->enabled
                ? new FirstPersonController($controls->jumpEnabled, $controls->moveParentBody, $controls->speed, sceneOwned: true)
                : null;
            $this->physics->reset();
            $this->visualEvents->enter($scene);
        }
    }

    /** @param callable(float|Vec3): void $apply @param (callable(): void)|null $complete */
    public function tween(float|Vec3 $from, float|Vec3 $to, float $duration, callable $apply,
        TweenEase $ease = TweenEase::Linear, ?callable $complete = null,
    ): Tween {
        $tween = new Tween($from, $to, $duration, $apply, $ease, $complete);
        $this->tweens[spl_object_id($tween)] = $tween;
        return $tween;
    }

    /** @internal Replaces any authored tween on the same transform property. */
    public function applyVisualTransform(Entity $target, string $property, Vec3 $to, float $duration = 0.0,
        TweenEase $ease = TweenEase::Linear,
    ): void {
        if (!in_array($property, ['position', 'rotation', 'scale'], true)) {
            throw new InvalidArgumentException('Choose a transform property.');
        }
        $channels = $this->visualTweens[$target] ?? [];
        ($channels[$property] ?? null)?->cancel();
        if ($duration <= 0.0) {
            $target->{$property} = $to;
            unset($channels[$property]);
        } else {
            $channels[$property] = $this->tween($target->{$property}, $to, $duration,
                static function (Vec3 $value) use ($target, $property): void {
                    $target->{$property} = $value;
                }, $ease, function () use ($target, $property): void {
                    $remaining = $this->visualTweens[$target] ?? [];
                    unset($remaining[$property]);
                    if ($remaining === []) {
                        unset($this->visualTweens[$target]);
                    } else {
                        $this->visualTweens[$target] = $remaining;
                    }
                    if ($this->active->contains($target)) {
                        $target->emitSignal('tween_finished', $property);
                    }
                });
        }
        if ($channels === []) {
            unset($this->visualTweens[$target]);
        } else {
            $this->visualTweens[$target] = $channels;
        }
    }

    public function update(Input $input, float $deltaTime): void
    {
        $input->updateActions($this->inputMap);
        $this->updateUi($input);
        if ($this->quitRequested) {
            return;
        }
        if ($this->updateGame !== null) {
            ($this->updateGame)($this, $input, $deltaTime);
        }

        $scene = $this->active;
        $this->sceneController?->update($scene, $input, $deltaTime, $scene->firstPerson?->sensitivity ?? 1.0);
        foreach ($scene->tree() as [$node]) {
            if ($this->active !== $scene) {
                break;
            }
            if ($node->hasScript() && $scene->contains($node)) {
                $this->updateNode($node, $input, $deltaTime);
            }
        }
        if ($scene === $this->active) {
            $scene->effectTime += $deltaTime;
            AnimationSystem::advance($scene, $deltaTime);
        }
        if ($scene === $this->active) {
            $this->visualEvents->advance($this, $input, $deltaTime);
        }
        if ($scene === $this->active) {
            foreach ($this->tweens as $id => $tween) {
                $tween->advance($deltaTime);
                if ($tween->finished()) {
                    unset($this->tweens[$id]);
                }
            }
        }
        if ($scene === $this->active) {
            $this->physics->advance($scene, $deltaTime);
        }
        $this->audio->update($this->active, $input);
    }

    /** @return list<CanvasLayer> */
    private function visibleLayers(): array
    {
        $layers = [];
        foreach ($this->active->entities() as $node) {
            if ($node instanceof CanvasLayer && $node->visible) {
                $layers[] = $node;
            }
        }
        return $layers;
    }

    /** @param list<CanvasLayer> $layers @return list<Control> */
    private static function overlayControls(array $layers): array
    {
        $controls = [];
        foreach ($layers as $layer) {
            foreach ($layer->controls() as $control) {
                $controls[] = $control;
            }
        }
        return $controls;
    }

    private function updateUi(Input $input): void
    {
        $layers = $this->visibleLayers();
        $menu = false;
        foreach ($layers as $layer) {
            if ($layer->menuInput) {
                $menu = true;
                break;
            }
        }
        $input->setUiCapture($menu, $menu);
        if ($menu) {
            if (!$this->menuInputActive) {
                $this->restoreMouseCapture = $input->isMouseCaptured();
            }
            $input->setMouseCaptured(false);
        } elseif ($this->menuInputActive && $this->restoreMouseCapture) {
            $input->setMouseCaptured(true);
        }
        $this->menuInputActive = $menu;
        if ($layers !== [] || $this->ui !== null) {
            $ui = $this->ui();
            $ui->update($input, self::overlayControls($layers));
            $input->setUiCapture($menu || $ui->capturesPointer(), $menu);
            $this->applyOverlayActions($layers);
        }
    }

    /** @param list<CanvasLayer> $layers */
    private function applyOverlayActions(array $layers): void
    {
        foreach ($layers as $layer) {
            foreach ($layer->takeActions() as [$action, $target]) {
                if (!$this->active->contains($layer) || $this->quitRequested) {
                    continue;
                }
                if ($action === 'hide') {
                    $layer->visible = false;
                } elseif ($action === 'quit') {
                    $this->quitRequested = true;
                } elseif (isset($this->scenes[$target])) {
                    $this->switchScene($target);
                } else {
                    $this->active->status = 'Menu scene missing - ' . $target;
                }
            }
        }
    }

    private function updateNode(Entity $node, Input $input, float $deltaTime): void
    {
        $source = $node->scriptSource;
        $path = $node->scriptPath;
        $key = $source ?? $path;
        try {
            $entry = $this->nodeUpdates[$node] ?? null;
            if ($entry === null || $entry['key'] !== $key) {
                $script = $source !== null
                    ? PhpSource::run($source)
                    : self::requireScript(NodeScriptPath::existing($path, $this->scriptDirectory));
                if (!is_callable($script)) {
                    throw new RuntimeException('The file must return a node update callback.');
                }
                $entry = ['key' => $key, 'update' => Closure::fromCallable($script)];
                $this->nodeUpdates[$node] = $entry;
            }
            ($entry['update'])($node, $this, $input, $deltaTime);
        } catch (Throwable $exception) {
            $label = $source !== null ? 'PHP script' : 'Script ' . basename($path);
            throw new RuntimeException($label . ' on ' . $node->name . ' - ' . $exception->getMessage(),
                previous: $exception);
        }
    }

    private static function requireScript(string $filename): mixed
    {
        return require $filename;
    }

}
