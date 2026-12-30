<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Animation\AnimationPlayer;
use GameEngine\Animation\AnimationTree;
use GameEngine\Animation\RigExample;
use GameEngine\Audio\AudioBuses;
use GameEngine\Audio\AudioFile;
use GameEngine\Audio\AudioStreamPlayer;
use GameEngine\Audio\AudioStreamPlayer2D;
use GameEngine\Audio\AudioStreamPlayer3D;
use GameEngine\EngineSettings;
use GameEngine\Gameplay\InputMap;
use GameEngine\Gameplay\FirstPersonSettings;
use GameEngine\Gameplay\VisualRule;
use GameEngine\Input;
use GameEngine\Physics\TriangleCollider;
use GameEngine\Project\AssetPath;
use GameEngine\Project\ExportOptions;
use GameEngine\Project\ExportPlatform;
use GameEngine\Project\NodeScriptPath;
use GameEngine\Project\PhpSource;
use GameEngine\Project\Project;
use GameEngine\Project\ProjectBuild;
use GameEngine\Project\ProjectFileImporter;
use GameEngine\Project\ProjectRuntime;
use GameEngine\Rendering\Hud;
use GameEngine\Rendering\RenderingBackend;
use GameEngine\Rendering\TextureImage;
use GameEngine\Rendering\ViewportBounds;
use GameEngine\Rendering\ViewportKind;
use GameEngine\Rendering\ViewportProjection;
use GameEngine\Scene\Area3D;
use GameEngine\Scene\AreaTriggerConnection;
use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\Bone3D;
use GameEngine\Scene\Camera;
use GameEngine\Scene\CameraEffect;
use GameEngine\Scene\CanvasLayer;
use GameEngine\Scene\CollisionObject3D;
use GameEngine\Scene\CollisionShape;
use GameEngine\Scene\Entity;
use GameEngine\Scene\GlobalLighting;
use GameEngine\Scene\GPUParticles3D;
use GameEngine\Scene\Light3D;
use GameEngine\Scene\LightKind;
use GameEngine\Scene\Material3D;
use GameEngine\Scene\Mesh;
use GameEngine\Scene\MeshInstance3D;
use GameEngine\Scene\Node3D;
use GameEngine\Scene\ParticleStyle;
use GameEngine\Scene\PhysicsBody3D;
use GameEngine\Scene\RigidBody3D;
use GameEngine\Scene\Scene;
use GameEngine\Scene\SceneComposer;
use GameEngine\Scene\SceneInstance3D;
use GameEngine\Scene\SkinnedMesh3D;
use GameEngine\Scene\Skeleton3D;
use GameEngine\Scene\StaticBody3D;
use GameEngine\Scene\TransformSnapshot;
use GameEngine\UI\Theme;
use GL\Math\Vec3;
use GL\Math\Vec4;
use GL\VectorGraphics\VGContext;
use InvalidArgumentException;
use RuntimeException;
use SplObjectStorage;
use Throwable;

/** @internal Object placement, selection, and transforms in the editor viewport. */
final class SceneEditor
{
    private const LOOK_DRAG_THRESHOLD = 5.0;
    private const ORTHOGRAPHIC_HALF_SIZE = 7.0;
    private const VIEW_GAP = 2;
    private const CAMERA_ICON_SIZE = 10.0;
    private const DEFAULT_FOG_DENSITY = 0.035;
    private const MODEL_EXTENSIONS = ['obj', 'gltf', 'glb', 'dae', 'fbx', 'blend'];
    private const COLLAPSED_SCENE_BUTTON_OFFSET = 34;
    private const PLAY_BUTTONS = [
        'stop' => [12, 10, 64, 30],
        'pause' => [82, 10, 80, 30],
        'step' => [168, 10, 62, 30],
        'profiler' => [236, 10, 88, 30],
    ];

    private readonly Mesh $cubeMesh;
    private ?Mesh $floorMesh = null;
    private readonly EditorToolbar $toolbar;
    private readonly FlyCamera $camera;
    private readonly SceneSidebar $sceneSidebar;
    private readonly InspectorSidebar $inspector;
    private readonly Scene $sceneDefaults;
    /** @var list<EditorScene> */
    private array $scenes;
    private EditorScene $active;
    /** @var array<string, ViewportProjection> */
    private array $views = [];
    private bool $fourViews = false;
    private ViewportKind $focusedView = ViewportKind::Perspective;
    private ?Project $project = null;
    private readonly EngineSettings $engineSettings;
    private readonly InterfaceFont $interfaceFont;
    private TextDialog|AnimationChoice|AudioBusEditor|InputMapEditor|AreaTriggerEditor|ExportDialog|VisualEventEditor|ToolForm|SceneContextMenu|MessageDialog|null $pathDialog = null;
    private ExitDialog|TextDialog|null $exitDialog = null;
    private AudioBuses $audioBuses;
    private InputMap $inputMap;
    /** @var array<string, ExportOptions> */
    private array $exportOptions = [];
    private ?CodeEditor $phpEditor = null;
    private ?AnimationTimeline $timeline = null;
    private ?AnimationGraphEditor $animationGraph = null;
    private ?MaterialEditor $materialEditor = null;
    private ?OverlayEditor $overlayEditor = null;
    private ?Material3D $materialClipboard = null;
    private ?ProjectRuntime $runtime = null;
    private bool $runtimePaused = false;
    private bool $profilerVisible = false;
    private bool $captureOnResume = false;
    private int $startScene = 0;
    private bool $sceneRowFocused = false;
    private bool $dirty = false;
    private bool $choosingParent = false;
    private bool $choosingInstance = false;
    private string $windowTitle = '';
    private float $cursorX = 0.0;
    private float $cursorY = 0.0;
    private string $notice = '';

    private ?TransformDrag $drag = null;
    /** @var array{float, float}|null */
    private ?array $viewportPress = null;
    /** @var array{float, float}|null */
    private ?array $lookCursor = null;
    /** @var array{string, float, float, bool}|null */
    private ?array $filePress = null;
    /** @var array{Vec3, Vec3, ?Bounds3D, ?Bounds3D, ?Vec3, ?Vec3}|null */
    private ?array $physicsGuide = null;

    public function __construct(Scene $scene)
    {
        $this->cubeMesh = Mesh::cube();
        $this->engineSettings = new EngineSettings();
        $this->interfaceFont = new InterfaceFont();
        $this->camera = new FlyCamera();
        $this->sceneDefaults = self::emptySceneLike($scene);
        $this->active = new EditorScene('Main', $scene);
        $this->scenes = [$this->active];
        $this->audioBuses = new AudioBuses();
        $this->inputMap = new InputMap();
        $this->inspector = new InspectorSidebar(
            $this->markDirty(...),
            $this->editNodeProperty(...),
            $this->chooseParent(...),
            $this->chooseNodeScript(...),
            fn (Entity $node) => $this->editNodeScript($node, null),
            $this->editGroups(...),
            $this->openSourceScene(...),
            $this->editMaterial(...),
            $this->editAnimation(...),
            $this->editSkyImage(...),
            $this->editAudio(...),
            $this->chooseCollision(...),
            $this->editTriggers(...),
            $this->editOverlay(...),
            $this->editCameraEffect(...),
            $this->editNodeTools(...),
        );
        $this->inspector->setLighting($scene->lighting);
        $this->inspector->setAudioBuses($this->audioBuses);
        $this->sceneSidebar = new SceneSidebar($this->createScene(...), $this->selectScene(...), $this->selectTreeNode(...),
            $this->treeDropError(...), $this->moveTreeNode(...));
        $this->toolbar = new EditorToolbar(
            function (): void {
                $this->selectObject($this->addCube());
            },
            $this->addCamera(...),
            $this->addNode(...),
            $this->addSceneNode(...),
            $this->chooseAsset(...),
            $this->toggleViews(...),
            $this->togglePreview(...),
            $this->projectAction(...),
            $this->play(...),
            $this->requestExit(...),
        );
    }

    public function addCube(bool $recordHistory = true): Entity
    {
        return $this->addMesh($this->cubeMesh, 'Cube', $recordHistory);
    }

    private function addNode(?Entity $parent = null): void
    {
        $node = new Node3D($this->active->nextObjectName('Node3D'));
        $this->addEntity($node, parent: $parent);
        $this->selectObject($node);
    }

    private function addSceneNode(string $type, ?Entity $parent = null): void
    {
        $this->finishPointerGesture();
        if ($type === 'Fog') {
            $this->enableFog();
            return;
        }
        if ($type === 'Terrain' || $type === 'Plane') {
            $this->createProceduralMesh($type, $parent);
            return;
        }
        $name = $this->active->nextObjectName($type);
        if ($type === 'Animated Rig') {
            $this->addAnimatedRig($name, $parent);
            return;
        }
        if ($type === 'CanvasLayer') {
            $node = new CanvasLayer($name);
        } elseif ($type === 'Static Floor') {
            $this->floorMesh ??= Mesh::cube([0.28, 0.36, 0.44]);
            $node = new StaticBody3D($this->floorMesh, $name);
            $node->position->y = -0.23;
            $node->scale = new Vec3(8.0, 0.2, 8.0);
        } elseif ($type === 'StaticBody3D') {
            $node = new StaticBody3D($this->cubeMesh, $name);
            if ($parent === null) {
                $node->position = $this->availableMeshPosition($this->cubeMesh);
            }
        } elseif (($kind = LightKind::tryFrom($type)) !== null) {
            $node = new Light3D($kind, $name);
            $node->position = new Vec3(0, 4, 0);
            $node->rotation->x = -M_PI_2;
            if ($kind === LightKind::Directional) {
                $node->rotation->x = -M_PI_4;
            }
        } elseif (in_array($type, ['AudioStreamPlayer', 'AudioStreamPlayer2D', 'AudioStreamPlayer3D'], true)) {
            $node = match ($type) {
                'AudioStreamPlayer2D' => new AudioStreamPlayer2D($name),
                'AudioStreamPlayer3D' => new AudioStreamPlayer3D($name),
                default => new AudioStreamPlayer($name),
            };
            $node->autoplay = true;
        } elseif (in_array($type, ['AnimationPlayer', 'AnimationTree', 'Skeleton3D', 'Bone3D'], true)) {
            $node = match ($type) {
                'AnimationPlayer' => new AnimationPlayer($name),
                'AnimationTree' => new AnimationTree($name),
                'Skeleton3D' => new Skeleton3D($name),
                'Bone3D' => new Bone3D($name),
            };
        } else {
            $node = match ($type) {
                'RigidBody3D' => new RigidBody3D($this->cubeMesh, $name),
                'GPU Particles' => new GPUParticles3D($name),
                default => new Area3D($name),
            };
            if ($parent === null) {
                $node->position = $this->availableMeshPosition($this->cubeMesh, $node instanceof RigidBody3D ? 3.0 : 0.0);
            }
        }

        $this->addEntity($node, parent: $parent);
        $this->selectObject($node);
    }

    private function createProceduralMesh(string $type, ?Entity $parent = null): void
    {
        $terrain = $type === 'Terrain';
        $fields = $terrain ? [
            'shape' => ['Shape', 'rolling', ['rolling' => 'Rolling', 'hill' => 'Hill', 'flat' => 'Flat']],
            'samples' => ['Samples Per Side', '33', 'Whole number from 2 to 129'],
            'spacing' => ['Sample Spacing', '0.78', 'Distance in world units'],
            'height' => ['Height Scale', '1', 'Nonnegative height multiplier'],
        ] : [
            'samples' => ['Tiles Per Side', '1', 'Whole number from 1 to 128'],
        ];
        $fields['collision'] = ['Static Collision', 'off', ['off' => 'Off', 'mesh' => 'Match Mesh']];
        $this->pathDialog = new ToolForm('Create ' . $type, $fields, function (array $set) use ($type, $terrain, $parent): ?string {
            $minimum = $terrain ? 2 : 1;
            $maximum = $terrain ? 129 : 128;
            $samples = filter_var($set['samples'], FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum, 'max_range' => $maximum]]);
            if ($samples === false) {
                throw new RuntimeException("Choose a whole number from $minimum to $maximum.");
            }
            if ($terrain && (!is_numeric($set['spacing']) || !is_numeric($set['height'])
                || (float) $set['spacing'] > 1.0e6 || (float) $set['height'] > 1.0e6)) {
                throw new RuntimeException('Enter finite spacing and height values.');
            }
            $mesh = $terrain ? Mesh::terrain($samples, (float) $set['spacing'], (float) $set['height'], $set['shape']) : Mesh::plane($samples);
            $node = new MeshInstance3D($mesh, $this->active->nextObjectName($type));
            if ($terrain) {
                $node->position = new Vec3(0, -1.65, 0);
            }
            $nodes = [[$node, null]];
            if ($set['collision'] === 'mesh') {
                $nodes[] = [new StaticBody3D(null, 'Static Collision', $mesh, CollisionShape::Mesh), $node];
            }
            $this->addBranch($node, $nodes, $parent);
            return null;
        }, 'Create');
    }

    private function enableFog(): void
    {
        $lighting = $this->active->scene->lighting ??= new GlobalLighting();
        if (!$lighting->enabled || $lighting->fogDensity <= 0.0) {
            $lighting->enabled = true;
            $lighting->fogDensity = $lighting->fogDensity > 0.0 ? $lighting->fogDensity : self::DEFAULT_FOG_DENSITY;
            $this->markDirty();
        }
        $this->inspector->setLighting($lighting);
        $this->inspector->showLightingControls();
    }

    private function editSkyImage(bool $clear): void
    {
        $lighting = $this->active->scene->lighting;
        if ($lighting === null) {
            return;
        }
        if ($clear) {
            $this->setSkyImage($lighting, null);
            return;
        }
        $directory = $this->project?->directory ?? (getcwd() ?: __DIR__);
        $assign = fn (string $path) => $this->setSkyImage($lighting, $path);
        $notice = '';
        if (MacFilePicker::isAvailable()) {
            try {
                $path = MacFilePicker::choose('Choose a Radiance HDR or JPEG sky image', $directory);
                if ($path !== null) {
                    $assign($path);
                }
                return;
            } catch (RuntimeException $error) {
                $notice = $error->getMessage();
            }
        }
        $this->pathDialog = new TextDialog('Load Sky Image', 'Radiance HDR or JPEG panorama', 'Load', $assign,
            path: $lighting->skyImagePath ?? '', notice: $notice);
    }

    private function setSkyImage(GlobalLighting $lighting, ?string $path): void
    {
        if ($path !== null) {
            $path = AssetPath::absolute($path, $this->project?->directory ?? (getcwd() ?: __DIR__));
            $path = realpath($path) ?: $path;
        }
        $before = $lighting->skyImagePath;
        if ($before === $path) {
            return;
        }
        if ($path !== null) {
            TextureImage::loadSky($path);
        }
        $lighting->skyImagePath = $path;
        $this->recordEdit(new SceneEdit(
            static fn () => $lighting->skyImagePath = $before,
            static fn () => $lighting->skyImagePath = $path,
        ));
    }

    private function addAnimatedRig(string $name, ?Entity $parent): void
    {
        [$root, $nodes] = RigExample::create($name);
        if ($parent === null) {
            $root->position = $this->availableMeshPosition($this->cubeMesh);
            $root->position->y = 0.0;
        }
        $this->addBranch($root, $nodes, $parent);
    }

    /** @param list<array{Entity, ?Entity}> $nodes */
    private function addBranch(Entity $root, array $nodes, ?Entity $parent = null): void
    {
        $scene = $this->active->scene;
        $add = function () use ($scene, $nodes, $root, $parent): void {
            foreach ($nodes as [$node, $nodeParent]) {
                $scene->add($node);
                $nodeParent = $node === $root ? $parent ?? $nodeParent : $nodeParent;
                if ($nodeParent !== null) {
                    $scene->reparent($node, $nodeParent);
                }
            }
            $this->selectObject($root);
        };
        $add();
        $this->recordEdit(new SceneEdit(fn () => $this->removeEntity($root), $add));
    }

    public function activeScene(): Scene
    {
        return $this->runtime?->scene() ?? $this->active->scene;
    }

    public function openProject(string $path): void
    {
        $project = Project::open($path);
        ['scenes' => $scenes, 'startScene' => $startScene, 'audioBuses' => $audioBuses, 'inputMap' => $inputMap] = $project->read();
        $this->scenes = array_map(static fn (array $entry): EditorScene => new EditorScene($entry['name'], $entry['scene']), $scenes);
        $this->startScene = $startScene;
        $this->switchScene($startScene);
        $this->project = $project;
        $this->sceneSidebar->fileSystem()->setProject($project->directory);
        $this->audioBuses = $audioBuses;
        $this->inputMap = $inputMap;
        $this->exportOptions = $project->exportOptions();
        $this->inspector->setAudioBuses($audioBuses);
        $this->dirty = false;
        $this->notice = 'Opened ' . $project->name();
    }

    public function createProject(string $path): void
    {
        $this->project = Project::create($path, $this->projectScenes(), $this->startScene, $this->audioBuses, $this->inputMap);
        $this->exportOptions = [];
        $this->sceneSidebar->fileSystem()->setProject($this->project->directory);
        $this->dirty = false;
        $this->notice = 'Created ' . $this->project->name();
    }

    /** @return list<array{name: string, scene: Scene}> */
    private function projectScenes(): array
    {
        return array_map(static fn (EditorScene $scene): array => ['name' => $scene->name, 'scene' => $scene->scene], $this->scenes);
    }

    private function projectAction(ProjectAction $action): void
    {
        $this->finishPointerGesture();
        $this->toolbar->closeMenu();
        if ($action === ProjectAction::Create || ($action === ProjectAction::Save && $this->project === null)) {
            $this->pathDialog = $this->projectDialog(ProjectAction::Create);
        } elseif ($action === ProjectAction::Open) {
            $this->chooseProject();
        } elseif ($action === ProjectAction::Export) {
            $this->showExportDialog();
        } elseif ($action === ProjectAction::Save) {
            try {
                $this->saveProject($this->project);
            } catch (RuntimeException $exception) {
                $this->notice = $exception->getMessage();
            }
        } elseif ($action === ProjectAction::InputMap) {
            $this->pathDialog = new InputMapEditor($this->inputMap, function (InputMap $map): void {
                if ($map->definition() !== $this->inputMap->definition()) {
                    $this->inputMap = $map;
                    $this->markDirty();
                }
            });
        } elseif ($action === ProjectAction::SetStartScene) {
            $this->startScene = array_search($this->active, $this->scenes, true);
            $this->markDirty();
            $this->notice = 'Start scene - ' . $this->active->name;
        } elseif ($action === ProjectAction::SetGameCamera && $this->active->selected instanceof Camera) {
            if ($this->active->selected->originScene !== null) {
                $this->notice = 'Choose the camera in its source scene.';
                return;
            }
            $this->activeScene()->setActiveCamera($this->active->selected);
            $this->markDirty();
            $this->notice = 'Game camera - ' . $this->active->selected->name;
        } elseif ($action === ProjectAction::EditGameScript) {
            $this->editGameScript();
        } elseif ($action === ProjectAction::InstanceScene) {
            if (count($this->scenes) < 2) {
                $this->notice = 'Create a second scene to instance it here.';
                return;
            }
            $this->choosingParent = false;
            $this->choosingInstance = true;
            $this->sceneSidebar->show();
            $this->notice = 'Choose a source in Scenes. Esc cancels.';
        } elseif ($action === ProjectAction::InheritScene) {
            $this->createInheritedScene();
        } elseif ($action === ProjectAction::SetGravity) {
            $this->editGravity();
        } elseif ($action === ProjectAction::PhysicsQuery) {
            $this->editPhysicsQuery($this->active->selected);
        } elseif ($action === ProjectAction::PlayerControls) {
            $this->editPlayerControls();
        } elseif ($action === ProjectAction::OverlayTheme) {
            $this->editOverlayTheme();
        } elseif ($action === ProjectAction::Environment) {
            $this->editEnvironment();
        } elseif ($action === ProjectAction::InterfaceFont) {
            $this->editInterfaceFont();
        } elseif ($action === ProjectAction::FrameLimit) {
            $this->editFrameLimit();
        } elseif ($action === ProjectAction::RenderingBackend) {
            $this->editRenderingBackend();
        } elseif ($action === ProjectAction::Undo) {
            $this->undoEdit();
        } elseif ($action === ProjectAction::Redo) {
            $this->redoEdit();
        } elseif ($action === ProjectAction::Profiler) {
            $this->profilerVisible = !$this->profilerVisible;
        } elseif ($action === ProjectAction::AudioBuses) {
            $this->pathDialog = new AudioBusEditor($this->audioBuses, function (AudioBuses $buses): void {
                if ($buses->definition() !== $this->audioBuses->definition()) {
                    $this->audioBuses = $buses;
                    $this->inspector->setAudioBuses($buses);
                    $this->markDirty();
                }
            });
        }
    }

    private function editFrameLimit(): void
    {
        $choices = [];
        foreach (EngineSettings::FRAME_LIMITS as $limit) {
            $choices[$limit] = $limit === 0 ? 'Uncapped' : $limit . ' FPS';
        }
        $this->pathDialog = new AnimationChoice('FPS Limit', $choices,
            fn (string $limit) => $this->engineSettings->setFrameLimit((int) $limit), current: $this->frameLimit(), confirm: true);
    }

    private function editRenderingBackend(): void
    {
        $choices = [];
        foreach (RenderingBackend::cases() as $backend) {
            $choices[$backend->value] = $backend->label();
        }
        $this->pathDialog = new AnimationChoice('Rendering Backend / Restart Required', $choices, function (string $value): void {
            $backend = RenderingBackend::from($value);
            if ($backend !== $this->renderingBackend()) {
                $this->engineSettings->setRenderingBackend($backend);
                $this->notice = 'Restart the engine to use ' . $backend->label() . '.';
            }
        }, current: $this->renderingBackend()->value, confirm: true);
    }

    private function editInterfaceFont(): void
    {
        $current = $this->interfaceFont->choice();
        $choices = ['pixel' => 'Original Pixel Font', 'system' => 'System Sans Serif', 'mono' => 'System Monospace'];
        $custom = !isset($choices[$current]);
        $choices['file'] = $custom ? 'Custom Font / ' . basename($current) : 'Choose Custom Font...';
        $this->pathDialog = new AnimationChoice('Editor Interface Font', $choices, function (string $choice) use ($custom, $current): void {
            if ($choice !== 'file') {
                $this->interfaceFont->apply($choice);
                return;
            }
            $path = $custom ? $current : '';
            $notice = '';
            if (MacFilePicker::isAvailable()) {
                try {
                    $selected = MacFilePicker::choose('Choose a TTF or OTF interface font', $custom ? dirname($path) : null);
                    if ($selected !== null) {
                        $this->interfaceFont->apply($selected);
                    }
                    return;
                } catch (RuntimeException $exception) {
                    $notice = $exception->getMessage();
                }
            }
            $this->pathDialog = new TextDialog('Custom Interface Font', 'Path to a TTF or OTF font', 'Apply',
                $this->interfaceFont->apply(...), path: $path, notice: $notice, errorTitle: 'Interface Font Error');
        }, current: $custom ? 'file' : $current, confirm: true);
    }

    private function editGravity(): void
    {
        $scene = $this->active->scene;
        $before = $scene->gravity->copy();
        $this->pathDialog = new TextDialog('Scene Gravity', 'World acceleration X, Y, Z', 'Apply', function (string $text) use ($scene, $before): void {
            $components = preg_split('/[\s,]+/', trim($text));
            if (count($components) !== 3) {
                throw new RuntimeException('Enter three numbers for X, Y, and Z.');
            }
            foreach ($components as $value) {
                if (!is_numeric($value) || !is_finite((float) $value) || abs((float) $value) > 3.4e38) {
                    throw new RuntimeException('Enter finite gravity components.');
                }
            }
            $after = new Vec3(...array_map(floatval(...), $components));
            if (Vec3::distance2($before, $after) === 0.0) {
                return;
            }
            $apply = static function (Vec3 $gravity) use ($scene): void {
                $scene->gravity = $gravity->copy();
            };
            $apply($after);
            $this->recordEdit(new SceneEdit(fn () => $apply($before), fn () => $apply($after)));
        }, path: sprintf('%.7g, %.7g, %.7g', $before->x, $before->y, $before->z));
    }

    private function editPlayerControls(): void
    {
        $scene = $this->activeScene();
        $before = $scene->firstPerson;
        $settings = $before ?? new FirstPersonSettings();
        $mode = $before === null ? 'script' : ($before->enabled ? 'first-person' : 'disabled');
        $switches = ['off' => 'Off', 'on' => 'On'];
        $this->pathDialog = new ToolForm('Scene Player Controls', [
            'mode' => ['Controller', $mode, ['script' => 'Use PHP Scripts', 'first-person' => 'Built-in First Person', 'disabled' => 'Disabled']],
            'jump' => ['Jump and Gravity', $settings->jumpEnabled ? 'on' : 'off', $switches],
            'body' => ['Move Camera Parent Body', $settings->moveParentBody ? 'on' : 'off', $switches],
            'speed' => ['Movement Speed', AnimationUi::number($settings->speed), 'World units per second'],
            'sensitivity' => ['Mouse Sensitivity', AnimationUi::number($settings->sensitivity), 'Positive multiplier'],
        ], function (array $set) use ($scene, $before): ?string {
            $after = null;
            if ($set['mode'] !== 'script') {
                if (!is_numeric($set['speed']) || !is_numeric($set['sensitivity'])
                    || (float) $set['speed'] > 3.4e38 || (float) $set['sensitivity'] > 3.4e38) {
                    throw new RuntimeException('Enter positive finite movement and sensitivity values.');
                }
                $after = new FirstPersonSettings($set['mode'] === 'first-person', $set['jump'] === 'on', $set['body'] === 'on',
                    (float) $set['speed'], (float) $set['sensitivity']);
            }
            if ($scene->firstPerson?->record() !== $after?->record()) {
                $scene->firstPerson = $after;
                $this->recordEdit(new SceneEdit(static fn () => $scene->firstPerson = $before, static fn () => $scene->firstPerson = $after));
            }
            return null;
        });
    }

    private function editOverlayTheme(): void
    {
        $scene = $this->activeScene();
        $before = $scene->overlayTheme;
        $theme = $before ?? new Theme();
        $fields = ['mode' => ['Theme', 'custom', ['custom' => 'Custom Theme', 'default' => 'Game Default']]];
        foreach (['face' => 'Surface', 'hover' => 'Hover', 'accent' => 'Accent', 'text' => 'Text', 'muted' => 'Disabled Text'] as $key => $label) {
            $fields[$key] = [$label . ' RGBA', implode(', ', $theme->{$key}), 'Four whole-number channels from 0 to 255'];
        }
        $fields['radius'] = ['Corner Radius', AnimationUi::number($theme->radius), 'Radius in pixels'];
        $fields['textPixelSize'] = ['Text Pixel Size', (string) $theme->textPixelSize, 'Whole number from 1 to 8'];
        $this->pathDialog = new ToolForm('Scene Overlay Theme', $fields, function (array $set) use ($scene, $before): ?string {
            $after = null;
            if ($set['mode'] === 'custom') {
                $definition = [];
                foreach (['face', 'hover', 'accent', 'text', 'muted'] as $key) {
                    $parts = preg_split('/[\s,]+/', trim($set[$key]));
                    if (count($parts) !== 4 || count(array_filter($parts, ctype_digit(...))) !== 4) {
                        throw new RuntimeException('Enter four whole-number color channels.');
                    }
                    $definition[$key] = array_map(intval(...), $parts);
                }
                $radius = $set['radius'];
                $size = filter_var($set['textPixelSize'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 8]]);
                if (!is_numeric($radius) || $size === false) {
                    throw new RuntimeException('Enter a radius and text pixel size from 1 to 8.');
                }
                $definition['radius'] = (float) $radius;
                $definition['textPixelSize'] = $size;
                $after = Theme::fromRecord($definition);
            }
            if ($scene->overlayTheme?->definition() !== $after?->definition()) {
                $scene->overlayTheme = $after;
                $this->recordEdit(new SceneEdit(static fn () => $scene->overlayTheme = $before, static fn () => $scene->overlayTheme = $after));
            }
            return null;
        });
    }

    private function editEnvironment(): void
    {
        $scene = $this->activeScene();
        $before = $scene->lighting;
        $volume = $before?->lightingVolume();
        $blend = $before?->skyBlend();
        $this->pathDialog = new ToolForm('Environment Options', [
            'volume' => ['Lighting Volume', $volume === null ? 'off' : 'on', ['off' => 'Off', 'on' => 'On']],
            'min' => ['Volume Minimum', $volume === null ? '-2, 0, -2' : self::formatVector($volume[0]->minimum), 'World X, Y and Z'],
            'max' => ['Volume Maximum', $volume === null ? '2, 3, 2' : self::formatVector($volume[0]->maximum), 'World X, Y and Z'],
            'brightness' => ['Volume Brightness', AnimationUi::number($volume[1] ?? 1.0), 'Brightness multiplier from 0 to 1'],
            'sky' => ['Second Sky Image', $blend[0] ?? '', 'HDR or image path. Blank clears the blend.'],
            'weight' => ['Sky Blend Weight', AnimationUi::number($blend[1] ?? 0.5), 'Blend weight from 0 to 1'],
        ], function (array $set) use ($scene, $before): ?string {
            $after = $before === null ? new GlobalLighting() : clone $before;
            $box = null;
            if ($set['volume'] === 'on') {
                $box = new Bounds3D(self::toolVector($set['min']), self::toolVector($set['max']));
                if (!$box->hasVolume()) {
                    throw new RuntimeException('The minimum must be below the maximum on every axis.');
                }
            }
            $brightness = self::unitInterval($set['brightness']);
            $weight = self::unitInterval($set['weight']);
            $path = $set['sky'] === '' ? null : AssetPath::absolute($set['sky'], $this->project?->directory ?? (getcwd() ?: __DIR__));
            if ($path !== null) {
                TextureImage::loadSky($path);
            }
            $after->setLightingVolume($box, $brightness);
            $after->setSkyBlend($path, $weight);
            $apply = function (?GlobalLighting $lighting) use ($scene): void {
                $scene->lighting = $lighting;
                $this->inspector->setLighting($lighting);
            };
            $apply($after);
            $this->recordEdit(new SceneEdit(fn () => $apply($before), fn () => $apply($after)));
            return null;
        });
    }

    private static function unitInterval(string $text): float
    {
        $value = (float) $text;
        if (!is_numeric($text) || !is_finite($value) || $value < 0.0 || $value > 1.0) {
            throw new RuntimeException('Choose brightness and blend weights from 0 to 1.');
        }
        return $value;
    }

    private function editGameScript(): void
    {
        if ($this->project === null) {
            $this->notice = 'Create a project to edit its game.php.';
            return;
        }
        $path = $this->project->scriptPath();
        $source = @file_get_contents($path);
        if ($source !== false) {
            $this->editPhpFile(realpath($path) ?: $path, $source, 'game.php');
            return;
        }
        $template = file_get_contents(ProjectRuntime::STARTER_SCRIPT);
        if ($template === false || file_exists($path) || is_link($path)) {
            $this->notice = 'Cannot read game.php.';
            return;
        }
        $this->phpEditor = new CodeEditor('game.php', $template,
            static fn (string $code) => Project::savePhpFile($path, null, $code));
    }

    private function chooseProject(): void
    {
        if (!MacFilePicker::isAvailable()) {
            $this->pathDialog = $this->projectDialog(ProjectAction::Open);
            return;
        }

        $directory = $this->project?->directory ?? (realpath(__DIR__ . '/../../projects') ?: null);
        $prompt = $this->dirty
            ? 'Select project.json. Opening a project replaces unsaved scene edits.'
            : 'Select project.json to open';
        try {
            $path = MacFilePicker::choose($prompt, $directory, 'public.json');
        } catch (RuntimeException $exception) {
            $this->pathDialog = $this->projectDialog(ProjectAction::Open, $exception->getMessage());
            return;
        }

        if ($path !== null) {
            try {
                $this->openProject($path);
            } catch (RuntimeException $exception) {
                $this->notice = $exception->getMessage();
            }
        }
    }

    private function showExportDialog(): void
    {
        if ($this->project === null) {
            $this->notice = 'Open or create a project to export a build.';
            return;
        }
        $this->pathDialog = new ExportDialog($this->project, $this->exportOptions, $this->exportBuild(...),
            $this->engineSettings->exportPlatform(),
            function (ExportPlatform $platform, array $settings): void {
                if ($platform !== $this->engineSettings->exportPlatform()) {
                    $this->engineSettings->setExportPlatform($platform);
                }
                if ($settings != $this->exportOptions) {
                    $this->exportOptions = $settings;
                    $this->markDirty();
                }
            });
    }

    /** @param array<string, ExportOptions> $settings */
    private function exportBuild(string $path, ExportPlatform $platform, array $settings): void
    {
        $directory = ProjectBuild::export($this->project ?? throw new RuntimeException('Open a project first.'), $path, [
            'scenes' => $this->projectScenes(),
            'startScene' => $this->startScene,
            'audioBuses' => $this->audioBuses,
            'inputMap' => $this->inputMap,
        ], $settings[$platform->value] ?? new ExportOptions(), $platform);
        if ($this->exportOptions != $settings) {
            $this->exportOptions = $settings;
            $this->markDirty();
        }
        $this->notice = 'Exported ' . $directory;
        $this->sceneSidebar->fileSystem()->refreshCurrentFolder();
    }

    private function saveProject(Project $project): void
    {
        $project->save($this->projectScenes(), $this->startScene, $this->audioBuses, $this->inputMap,
            exports: $this->exportOptions);
        $this->dirty = false;
        $this->notice = 'Saved ' . $project->name();
    }

    public function requestExit(Input $input): void
    {
        if ($this->exitDialog !== null) {
            return;
        }

        $this->finishPointerGesture();
        $this->inspector->commitEdit();
        $this->toolbar->closeMenu();
        if (!$this->dirty) {
            $input->requestClose();
            return;
        }

        $input->setMouseCaptured(false);
        $this->exitDialog = new ExitDialog(function (Input $input): void {
            if ($this->project === null) {
                $this->exitDialog = $this->projectDialog(ProjectAction::Create, afterSubmit: $input->requestClose(...));
                return;
            }

            $this->saveProject($this->project);
            $input->requestClose();
        });
    }

    /** @param (Closure(): void)|null $afterSubmit Runs once the project is opened or created. */
    private function projectDialog(ProjectAction $action, string $error = '', ?Closure $afterSubmit = null): TextDialog
    {
        $opening = $action === ProjectAction::Open;
        $dialog = new TextDialog(
            $action->value,
            $opening ? 'Project folder or project.json' : 'Folder for the current scenes',
            $opening ? 'Open' : 'Create',
            function (string $path) use ($opening, $afterSubmit): void {
                if ($path === '') {
                    throw new RuntimeException('Enter a project path.');
                }
                if ($opening) {
                    $this->openProject($path);
                } else {
                    $this->createProject($path);
                }
                $afterSubmit?->__invoke();
            },
            path: $opening ? '' : 'projects/My Game',
            notice: $opening && $this->dirty ? 'Opening replaces unsaved scene edits.' : '',
        );
        $dialog->error = $error;
        return $dialog;
    }

    private function markDirty(): void
    {
        $this->dirty = true;
    }

    private function play(): void
    {
        $this->finishPointerGesture();
        $this->toolbar->closeMenu();
        try {
            $index = array_search($this->active, $this->scenes, true);
            $this->runtime = new ProjectRuntime($this->projectScenes(), $index, $this->project, $this->audioBuses, $this->inputMap,
                editorPlay: true);
            $this->runtimePaused = $this->captureOnResume = false;
            $this->notice = '';
        } catch (Throwable $exception) {
            $this->notice = 'Play failed - ' . $exception->getMessage();
        }
    }

    private function updateRuntime(Input $input, float $deltaTime): void
    {
        $control = $this->runtimeButtonClicked($input);
        if ($input->wasPressed(GLFW_KEY_ESCAPE) || $input->wasPressed(GLFW_KEY_F8) || $control === 'stop') {
            $this->stopRuntime($input);
            return;
        }
        try {
            if ($control === 'profiler') {
                $this->profilerVisible = !$this->profilerVisible;
                return;
            }
            if ($input->wasPressed(GLFW_KEY_F6) || $control === 'pause') {
                $this->runtimePaused = !$this->runtimePaused;
                $this->runtime->setAudioPaused($this->runtimePaused);
                if ($this->runtimePaused) {
                    $this->captureOnResume = $input->isMouseCaptured();
                    $input->setMouseCaptured(false);
                } elseif ($this->captureOnResume) {
                    $input->setMouseCaptured(true);
                }
                if ($control === 'pause') {
                    return;
                }
            }
            if ($this->runtimePaused && !$input->wasPressed(GLFW_KEY_F7) && $control !== 'step') {
                return;
            }
            if ($control === 'step') {
                $input->endFrame();
            }
            $this->runtime->update($input, $this->runtimePaused ? 1.0 / 60.0 : $deltaTime);
            if ($this->runtime->quitRequested()) {
                $this->stopRuntime($input);
                return;
            }
            if ($this->runtimePaused) {
                $input->setMouseCaptured(false);
            }
        } catch (Throwable $exception) {
            $this->stopRuntime($input);
            $this->notice = 'Game error - ' . $exception->getMessage();
        }
    }

    private function runtimeButtonClicked(Input $input): ?string
    {
        if ($input->isMouseCaptured() || (!$this->runtimePaused && $this->runtime->hasVisibleOverlay())) {
            return null;
        }
        foreach ($input->mousePresses(GLFW_MOUSE_BUTTON_LEFT) as [$x, $y]) {
            foreach (self::PLAY_BUTTONS as $action => $bounds) {
                if (($action !== 'step' || $this->runtimePaused) && AnimationUi::hit($bounds, $x, $y)) {
                    return $action;
                }
            }
        }
        return null;
    }

    private function stopRuntime(Input $input): void
    {
        $input->setMouseCaptured(false);
        $this->runtime?->closeAudio();
        $this->runtime = null;
    }

    private function updateWindowTitle(Input $input): void
    {
        $title = ($this->project?->name() ?? 'Untitled') . ($this->dirty ? ' *' : '')
            . ($this->runtime === null ? ' - PHP Game Engine' : ' - Playing');
        if ($this->windowTitle !== $title) {
            $this->windowTitle = $title;
            $input->setWindowTitle($title);
        }
    }

    /** @return list<ViewportProjection> */
    public function viewports(): array
    {
        return array_values($this->views);
    }

    public function renderScene(): Scene
    {
        return $this->timeline?->scene ?? $this->animationGraph?->scene ?? $this->overlayEditor?->scene ?? $this->activeScene();
    }

    public function showFps(): bool
    {
        return $this->overlayEditor === null && !($this->runtime?->hasVisibleOverlay() ?? false);
    }

    public function showProfiler(): bool
    {
        return $this->profilerVisible;
    }

    public function frameLimit(): int
    {
        return $this->engineSettings->frameLimit();
    }

    public function renderingBackend(): RenderingBackend
    {
        return $this->engineSettings->renderingBackend();
    }

    private function addCamera(?Entity $parent = null): void
    {
        $this->finishPointerGesture();
        $scene = $this->activeScene();
        $offset = $scene->cameraTarget - $scene->cameraPosition;
        $forward = Vec3::normalized($offset);
        $right = Vec3::normalized(Vec3::cross($forward, new Vec3(0, 1, 0)));
        $distance = min(4.0, $offset->length() * 0.35);
        $camera = new Camera($this->active->nextObjectName('Camera'));
        $camera->position = $scene->cameraPosition + $forward * $distance + $right * ($distance * 0.23);
        $camera->aimAt($scene->cameraTarget);
        $this->addEntity($camera, parent: $parent);
        $this->selectObject($camera);
    }

    private function toggleViews(): void
    {
        $this->fourViews = !$this->fourViews;
        $this->focusedView = ViewportKind::Perspective;
    }

    private function togglePreview(): void
    {
        if ($this->active->previewCamera !== null) {
            $this->active->previewCamera = null;
        } elseif ($this->active->selected instanceof Camera) {
            $this->active->previewCamera = $this->active->selected;
        }
    }

    private function canPreview(): bool
    {
        return $this->active->previewCamera !== null || $this->active->selected instanceof Camera;
    }

    private function editCameraEffect(Camera $camera): void
    {
        $choices = [];
        foreach (CameraEffect::cases() as $effect) {
            $choices[$effect->value] = $effect->label();
        }
        $this->pathDialog = new AnimationChoice('Camera View Effect', $choices, function (string $value) use ($camera): void {
            $before = $camera->viewEffect;
            $after = CameraEffect::from($value);
            if ($after !== $before) {
                $camera->viewEffect = $after;
                $this->recordEdit(new SceneEdit(
                    static fn () => $camera->viewEffect = $before,
                    static fn () => $camera->viewEffect = $after,
                ));
            }
        }, current: $camera->viewEffect->value);
    }

    private function createScene(): void
    {
        $number = count($this->scenes) + 1;
        $names = array_map(static fn (EditorScene $scene): string => $scene->name, $this->scenes);
        while (in_array("Scene $number", $names, true)) {
            ++$number;
        }
        $this->scenes[] = new EditorScene("Scene $number", self::emptySceneLike($this->sceneDefaults));
        $this->markDirty();
        $this->switchScene(array_key_last($this->scenes));
        $this->sceneRowFocused = true;
    }

    private function createInheritedScene(): void
    {
        $source = $this->active;
        $base = $source->name . ' Variant';
        $name = $base;
        $names = array_column($this->projectScenes(), 'name');
        for ($suffix = 2; in_array($name, $names, true); ++$suffix) {
            $name = $base . ' ' . $suffix;
        }
        $scene = self::emptySceneLike($source->scene);
        $scene->baseScene = $source->name;
        $this->scenes[] = new EditorScene($name, $scene);
        $this->markDirty();
        $this->switchScene(array_key_last($this->scenes));
        $this->sceneRowFocused = true;
    }

    private function selectScene(int $index): void
    {
        if (!$this->choosingInstance) {
            $this->switchScene($index);
            $this->sceneRowFocused = true;
            return;
        }

        $source = $this->scenes[$index] ?? null;
        $this->choosingInstance = false;
        if ($source === null) {
            return;
        }
        try {
            $this->addSceneInstance($source->name);
        } catch (RuntimeException $exception) {
            $this->notice = $exception->getMessage();
        }
    }

    private function checkInstanceSource(string $source): void
    {
        (new SceneComposer($this->projectScenes()))->checkInstance($source, $this->active->name);
    }

    private function addSceneInstance(string $source, ?Entity $parent = null): void
    {
        $this->checkInstanceSource($source);
        $instance = new SceneInstance3D($source, $this->active->nextObjectName($source));
        $this->addEntity($instance, parent: $parent);
        $this->refreshSceneLinks();
        $this->selectObject($instance);
        $this->notice = 'Instanced ' . $source;
    }

    private function openSceneContextMenu(float $x, float $y): void
    {
        $count = count($this->scenes);
        $index = $this->sceneSidebar->sceneAt($x, $y, $count);
        $node = $this->sceneSidebar->objectAt($x, $y, $count, $this->active);
        $parent = $node?->originScene === null ? $node : null;
        $this->toolbar->closeMenu();
        $this->choosingInstance = false;
        $this->choosingParent = false;
        $actions = [];
        if ($index !== null) {
            $this->selectScene($index);
            $target = $this->active;
            $actions['Delete Scene'] = fn () => $this->confirmDeleteScene($target);
        } else {
            $this->selectObject($node);
        }
        $addLabel = match (true) {
            $parent !== null => 'Add Child Node...',
            $node !== null => 'Add Node at Root...',
            default => 'Add Node...',
        };
        $this->pathDialog = new SceneContextMenu($x, $y, [
            $addLabel => fn () => $this->chooseSceneNode($parent),
        ] + $actions);
    }

    private function chooseSceneNode(?Entity $parent): void
    {
        $this->pathDialog = new AnimationChoice($parent === null ? 'Add Node' : 'Add Child Node / ' . $parent->name,
            EditorToolbar::nodeChoices(), function (string $type) use ($parent): void {
                match ($type) {
                    'Cube' => $this->selectObject($this->addMesh($this->cubeMesh, 'Cube', parent: $parent)),
                    'Camera' => $this->addCamera($parent),
                    'Node3D' => $this->addNode($parent),
                    'Import Asset', 'SkinnedMesh3D' => $this->chooseAsset($parent, skinned: $type === 'SkinnedMesh3D'),
                    'SceneInstance3D' => $this->chooseSceneSource($parent),
                    default => $this->addSceneNode($type, $parent),
                };
            });
    }

    private function chooseSceneSource(?Entity $parent): void
    {
        $choices = [];
        foreach ($this->scenes as $index => $scene) {
            if ($scene !== $this->active) {
                $choices[$index] = $scene->name;
            }
        }
        if ($choices === []) {
            throw new RuntimeException('Create a second scene to instance it here.');
        }
        $this->pathDialog = new AnimationChoice('Choose a Scene to Instance', $choices,
            fn (string $index) => $this->addSceneInstance($this->scenes[(int) $index]->name, $parent));
    }

    private function confirmDeleteScene(EditorScene $target): void
    {
        $this->finishPointerGesture();
        if (count($this->scenes) === 1) {
            $this->pathDialog = new MessageDialog('Cannot Delete Scene', 'The project needs at least one scene.');
            return;
        }
        $links = [];
        $actions = [];
        foreach ($this->scenes as $entry) {
            if ($entry === $target) {
                continue;
            }
            if ($entry->scene->baseScene === $target->name) {
                $links[$entry->name] = true;
            }
            foreach ($entry->scene->authoredEntities() as $node) {
                if ($node instanceof SceneInstance3D && $node->sourceScene === $target->name) {
                    $links[$entry->name] = true;
                }
                foreach ($node->visualRules() as $rule) {
                    if (in_array($rule->action, ['switch', 'spawn'], true) && $rule->value === $target->name) {
                        $actions[$entry->name] = true;
                    }
                }
                if ($node instanceof CanvasLayer) {
                    foreach ($node->definition()['widgets'] as $widget) {
                        if ($widget['action'] === 'scene' && $widget['target'] === $target->name) {
                            $actions[$entry->name] = true;
                        }
                    }
                }
            }
        }
        if ($links !== []) {
            $this->pathDialog = new MessageDialog('Cannot Delete Scene',
                $target->name . ' is an inheritance or instance source for ' . implode(', ', array_keys($links)) . '. Remove those links first.');
            return;
        }
        $message = 'Delete "' . $target->name . '" and its nodes from the project?';
        if ($actions !== []) {
            $message .= "\n\nRetarget the visual events or overlay buttons in " . implode(', ', array_keys($actions)) . ' that use this scene.';
        }
        $this->pathDialog = new MessageDialog('Delete Scene', $message, fn () => $this->deleteScene($target));
    }

    private function deleteScene(EditorScene $target): void
    {
        $index = array_search($target, $this->scenes, true);
        $start = $this->scenes[$this->startScene];
        array_splice($this->scenes, $index, 1);
        $replacement = min($index, count($this->scenes) - 1);
        $this->startScene = $target === $start ? $replacement : array_search($start, $this->scenes, true);
        $this->switchScene($target === $this->active ? $replacement : array_search($this->active, $this->scenes, true));
        $this->sceneRowFocused = false;
        $this->markDirty();
        $this->notice = 'Deleted scene ' . $target->name;
    }

    private function openSourceScene(Entity $node): void
    {
        $name = $node instanceof SceneInstance3D ? $node->sourceScene : $node->originScene;
        foreach ($this->scenes as $index => $scene) {
            if ($scene->name === $name) {
                $this->switchScene($index);
                return;
            }
        }
    }

    private function refreshSceneLinks(): void
    {
        $scene = $this->active->scene;
        (new SceneComposer($this->projectScenes()))->preview($this->active->name);
        if ($this->active->previewCamera !== null && !$scene->contains($this->active->previewCamera)) {
            $this->active->previewCamera = null;
        }
        if ($this->active->selected !== null && !$scene->contains($this->active->selected)) {
            $this->selectObject(null);
        }
    }

    private static function emptySceneLike(Scene $source): Scene
    {
        $scene = new Scene();
        $scene->cameraPosition = $source->cameraPosition->copy();
        $scene->cameraTarget = $source->cameraTarget->copy();
        $scene->gravity = $source->gravity->copy();
        $scene->showGrid = $source->showGrid;
        $scene->lighting = $source->lighting === null ? null : clone $source->lighting;
        $scene->firstPerson = $source->firstPerson;
        $scene->overlayTheme = $source->overlayTheme === null ? null : clone $source->overlayTheme;

        return $scene;
    }

    private function switchScene(int $index): void
    {
        $next = $this->scenes[$index] ?? null;
        if ($next === null || $next === $this->active) {
            return;
        }

        $this->finishPointerGesture();
        $this->toolbar->closeMenu();
        $this->notice = '';
        $this->choosingInstance = false;
        $this->active = $next;
        $this->refreshSceneLinks();
        $this->inspector->setLighting($next->scene->lighting);
        $this->sceneSidebar->revealScene($index, count($this->scenes));
        $this->selectObject($next->selected);
    }

    private function selectObject(?Entity $entity): void
    {
        $this->sceneRowFocused = false;
        $this->inspector->cancelEdit();
        if ($this->choosingParent) {
            $this->choosingParent = false;
            $this->notice = '';
        }
        $this->active->selected = $entity;
        $this->toolbar->setScaleAvailable(!$entity instanceof Camera && $entity?->originScene === null);
        if ($entity !== null) {
            $this->sceneSidebar->revealObject($entity, count($this->scenes), $this->active);
        }
    }

    private function chooseParent(): void
    {
        $this->choosingInstance = false;
        $this->choosingParent = !$this->choosingParent;
        $this->notice = $this->choosingParent ? 'Choose a parent in the Scene Tree. Esc cancels.' : '';
        if ($this->choosingParent) {
            $this->sceneSidebar->show();
        }
    }

    private function selectTreeNode(?Entity $parent): void
    {
        $entity = $this->active->selected;
        if (!$this->choosingParent || $entity === null) {
            $this->selectObject($parent);
            return;
        }
        $this->choosingParent = false;
        $this->notice = '';
        $this->moveTreeNode($entity, $parent, TreeDropPosition::Child);
    }

    private function treeDropError(Entity $entity, ?Entity $target, TreeDropPosition $position): ?string
    {
        if ($entity->originScene !== null) {
            return 'Edit this node in ' . $entity->originScene . '.';
        }
        $scene = $this->activeScene();
        $parent = $target;
        if ($position !== TreeDropPosition::Child) {
            if ($target === null || $target === $entity || !$scene->contains($target)) {
                return 'Choose another row in the Scene Tree.';
            }
            $parent = $target->parent();
        }
        if ($target?->originScene !== null || $parent?->originScene !== null) {
            return 'Choose a local node or a scene instance root.';
        }
        return $scene->reparentError($entity, $parent);
    }

    private function moveTreeNode(Entity $entity, ?Entity $target, TreeDropPosition $position): void
    {
        $error = $this->treeDropError($entity, $target, $position);
        if ($error !== null) {
            $this->notice = $error;
            return;
        }
        if ($position !== TreeDropPosition::Child && $target !== null) {
            $this->reorderTreeNode($entity, $target, $position);
            return;
        }
        $previous = $entity->parent();
        if ($previous === $target) {
            return;
        }

        $this->applyParent($entity, $target);
        $this->recordEdit(new SceneEdit(
            fn () => $this->applyParent($entity, $previous),
            fn () => $this->applyParent($entity, $target),
        ));
    }

    private function reorderTreeNode(Entity $entity, Entity $target, TreeDropPosition $position): void
    {
        $parent = $target->parent();
        $previousParent = $entity->parent();
        $ordered = iterator_to_array($this->activeScene()->authoredEntities(), false);
        if ($parent === $previousParent) {
            $siblings = array_values(array_filter($ordered, static fn (Entity $node): bool => $node->parent() === $parent));
            $current = array_search($entity, $siblings, true);
            $neighbor = $current + ($position === TreeDropPosition::Before ? 1 : -1);
            if (($siblings[$neighbor] ?? null) === $target) {
                return;
            }
        }

        // Anchor history to authored nodes so refreshing generated scene instances doesn't shift it.
        $previous = $ordered[array_search($entity, $ordered, true) + 1] ?? null;
        $before = $target;
        if ($position === TreeDropPosition::After) {
            $index = array_search($target, $ordered, true) + 1;
            $before = $ordered[$index] ?? null;
            if ($before === $entity) {
                $before = $ordered[$index + 1] ?? null;
            }
        }
        $this->applyTreeOrder($entity, $parent, $before);
        $this->recordEdit(new SceneEdit(
            fn () => $this->applyTreeOrder($entity, $previousParent, $previous),
            fn () => $this->applyTreeOrder($entity, $parent, $before),
        ));
    }

    private function applyTreeOrder(Entity $entity, ?Entity $parent, ?Entity $before): void
    {
        $this->activeScene()->moveBefore($entity, $parent, $before);
        $this->selectObject($entity);
    }

    private function applyParent(Entity $entity, ?Entity $parent): void
    {
        $this->activeScene()->reparent($entity, $parent);
        $this->selectObject($entity);
    }

    private function editNodeProperty(Entity $entity, string $property, ?string $axis, float $value): void
    {
        if ($axis === null) {
            $previous = $entity->{$property};
            $value = is_int($previous) ? (int) round($value) : $value;
            if ($previous !== $value) {
                $apply = function (float|int $next) use ($entity, $property): void {
                    $entity->{$property} = $next;
                    $this->selectObject($entity);
                };
                $apply($value);
                $this->recordEdit(new SceneEdit(fn () => $apply($previous), fn () => $apply($value)));
            }
            return;
        }

        $before = TransformSnapshot::capture($entity);
        $entity->{$property}->{$axis} = $value;
        $this->recordTransform($entity, $before);
    }

    private function chooseNodeScript(Entity $node): void
    {
        if ($node->scriptSource === null && $node->scriptPath !== null) {
            try {
                $file = NodeScriptPath::existing($node->scriptPath, $this->project?->directory ?? (getcwd() ?: __DIR__));
                $source = @file_get_contents($file);
                if ($source === false) {
                    throw new RuntimeException('Cannot read script file.');
                }
                $this->editPhpFile($file, $source, $node->name . ' / ' . basename($file));
            } catch (RuntimeException $exception) {
                $this->notice = $exception->getMessage();
            }
            return;
        }

        $this->phpEditor = new CodeEditor($node->name, $node->scriptSource ?? PhpSource::NODE_TEMPLATE,
            fn (string $source) => $this->editNodeScript($node, $source));
    }

    private function editPhpFile(string $path, string $source, string $title): void
    {
        $this->phpEditor = new CodeEditor($title, $source, static function (string $updated) use ($path, $source): void {
            if ($updated !== str_replace(["\r\n", "\r"], "\n", $source)) {
                Project::savePhpFile($path, $source, $updated);
            }
        });
    }

    private function openProjectPhpFile(string $path): void
    {
        $directory = $this->project?->directory;
        clearstatcache(true, $path);
        $file = realpath($path);
        if ($directory === null || $file === false || !is_file($file) || !ProjectFileImporter::contains($directory, $file)
            || ($source = @file_get_contents($file)) === false) {
            $this->notice = 'Cannot read project PHP file.';
            return;
        }
        $this->editPhpFile($file, $source, AssetPath::forProject($path, $directory));
    }

    private function editNodeScript(Entity $node, ?string $source, ?string $path = null): void
    {
        $previous = [$node->scriptSource, $node->scriptPath];
        if ([$source, $path] === $previous) {
            return;
        }
        $this->applyNodeScript($node, $source, $path);
        $this->recordEdit(new SceneEdit(
            fn () => $this->applyNodeScript($node, ...$previous),
            fn () => $this->applyNodeScript($node, $source, $path),
        ));
    }

    private function applyNodeScript(Entity $node, ?string $source, ?string $path): void
    {
        $node->scriptSource = $source;
        $node->scriptPath = $path;
        $this->selectObject($node);
    }

    private function editGroups(Entity $node): void
    {
        $previous = $node->groups();
        $this->pathDialog = new TextDialog(
            'Node Groups',
            'Enter names separated by commas',
            'Apply',
            function (string $text) use ($node, $previous): void {
                $groups = array_values(array_unique(array_filter(array_map('trim', explode(',', $text)), static fn (string $name): bool => $name !== '')));
                if ($groups === $previous) {
                    return;
                }
                $apply = function (array $next) use ($node): void {
                    foreach ($node->groups() as $group) {
                        $node->removeFromGroup($group);
                    }
                    foreach ($next as $group) {
                        $node->addToGroup($group);
                    }
                    $this->selectObject($node);
                };
                $apply($groups);
                $this->recordEdit(new SceneEdit(fn () => $apply($previous), fn () => $apply($groups)));
            },
            path: implode(', ', $previous),
            placeholder: 'Example  enemies, props',
        );
    }

    private function editNodeTools(Entity $node): void
    {
        $tools = ['events' => 'Visual Events (' . count($node->visualRules()) . ')', 'query' => 'Test Physics Query from This Node',
            'delete' => 'Delete Selected Node'];
        if ($node instanceof MeshInstance3D) {
            $tools['lod'] = 'Mesh LOD Levels (' . count($node->lods()) . ')';
        }
        if ($node instanceof GPUParticles3D) {
            $tools['style'] = 'Particle Style / ' . ucfirst($node->style->value);
            $tools['color'] = 'Particle Color';
        }
        if ($node instanceof Camera) {
            $tools['fov'] = 'Camera Field of View';
        }
        if ($node instanceof RigidBody3D) {
            $tools['velocity'] = 'Initial Linear Velocity';
        }
        if ($node instanceof Light3D) {
            $tools['volume'] = 'Limit to Lighting Volume / ' . ($node->limitToLightingVolume ? 'On' : 'Off');
        }
        $this->pathDialog = new AnimationChoice('Node Tools / ' . $node->name, $tools, function (string $tool) use ($node): void {
            match ($tool) {
                'events' => $this->editVisualEvents($node),
                'query' => $this->editPhysicsQuery($node),
                'delete' => $this->deleteSelected(),
                'lod' => $this->editLods($node),
                'style' => $this->pathDialog = new AnimationChoice('Choose Particle Style',
                    ['point' => 'Point', 'flame' => 'Flame', 'ember' => 'Ember'],
                    fn (string $style) => $this->changeToolProperty($node, 'style', ParticleStyle::from($style)), current: $node->style->value),
                'color' => $this->editParticleColor($node),
                'fov' => $this->pathDialog = AnimationUi::numericField('Field of View', 'Vertical angle in degrees', $node->fieldOfView,
                    function (float $value) use ($node): void {
                        if ($value <= 0.0 || $value >= 180.0) {
                            throw new RuntimeException('Choose an angle between 0 and 180.');
                        }
                        $this->changeToolProperty($node, 'fieldOfView', $value);
                    }),
                'velocity' => $this->editInitialVelocity($node),
                'volume' => $this->changeToolProperty($node, 'limitToLightingVolume', !$node->limitToLightingVolume),
            };
        });
    }

    private function editVisualEvents(Entity $node): void
    {
        $scenes = array_map(static fn (EditorScene $scene): string => $scene->name, $this->scenes);
        $this->pathDialog = new VisualEventEditor($this->activeScene(), $node, $scenes, array_keys($this->inputMap->actions()),
            function (array $rules) use ($node): void {
                $before = $node->visualRules();
                $records = static fn (array $rules): array => array_map(static fn (VisualRule $rule): array => $rule->record(), $rules);
                if ($records($before) !== $records($rules)) {
                    $node->setVisualRules($rules);
                    $this->recordEdit(new SceneEdit(fn () => $node->setVisualRules($before), fn () => $node->setVisualRules($rules)));
                }
            });
    }

    private function changeToolProperty(Entity $node, string $property, mixed $value): void
    {
        $before = $node->{$property};
        if ($before === $value) {
            return;
        }
        $apply = static function (mixed $next) use ($node, $property): void {
            $node->{$property} = $next instanceof Vec3 ? $next->copy() : $next;
        };
        $apply($value);
        $this->recordEdit(new SceneEdit(fn () => $apply($before), fn () => $apply($value)));
    }

    private function editParticleColor(GPUParticles3D $node): void
    {
        $this->pathDialog = new TextDialog('Particle Color', 'Red, green and blue from 0 to 1', 'Apply',
            function (string $text) use ($node): void {
                $color = self::toolVector($text);
                $rgb = [$color->x, $color->y, $color->z];
                if (min($rgb) < 0.0 || max($rgb) > 1.0) {
                    throw new RuntimeException('Choose color channels from 0 to 1.');
                }
                $this->changeToolProperty($node, 'color', $rgb);
            }, path: implode(', ', $node->color));
    }

    private function editInitialVelocity(RigidBody3D $node): void
    {
        $velocity = $node->linearVelocity;
        $this->pathDialog = new TextDialog('Initial Linear Velocity', 'World X, Y and Z in units per second', 'Apply',
            fn (string $text) => $this->changeToolProperty($node, 'linearVelocity', self::toolVector($text)),
            path: self::formatVector($velocity));
    }

    private function editLods(MeshInstance3D $node): void
    {
        $labels = ['add' => '+ Add a Level'];
        foreach ($node->lods() as $index => [$distance, $mesh]) {
            $labels[$index] = 'At ' . AnimationUi::number($distance) . ' units / ' . intdiv(count($mesh->vertices), 18) . ' triangles';
        }
        $this->pathDialog = new AnimationChoice('Mesh LOD Levels / ' . $node->name, $labels, function (string $selection) use ($node): void {
            if ($selection === 'add') {
                $this->chooseLodMesh($node, null);
                return;
            }
            $index = (int) $selection;
            $this->pathDialog = new AnimationChoice('Edit Mesh LOD', ['distance' => 'Change Distance', 'mesh' => 'Choose Mesh', 'remove' => 'Remove Level'],
                function (string $action) use ($node, $index): void {
                    [$distance, $mesh] = $node->lods()[$index];
                    if ($action === 'remove') {
                        $levels = $node->lods();
                        array_splice($levels, $index, 1);
                        $this->applyLods($node, $levels);
                    } elseif ($action === 'mesh') {
                        $this->chooseLodMesh($node, $index);
                    } else {
                        $this->editLodDistance($node, $mesh, $index, $distance);
                    }
                });
        });
    }

    private function chooseLodMesh(MeshInstance3D $node, ?int $index): void
    {
        $labels = ['cube' => 'Cube', 'plane' => 'Plane'];
        $meshes = ['cube' => $this->cubeMesh, 'plane' => Mesh::plane()];
        foreach ($this->activeScene()->tree() as [$candidate]) {
            if ($candidate instanceof MeshInstance3D && $candidate !== $node) {
                $key = spl_object_id($candidate);
                $meshes[$key] = $candidate->mesh;
                $path = $this->activeScene()->pathTo($candidate);
                $labels[$key] = $candidate->name . ($path === null ? '' : ' / ' . $path);
            }
        }
        $distance = $index === null ? (($node->lods()[count($node->lods()) - 1][0] ?? 0.0) + 15.0) : $node->lods()[$index][0];
        $this->pathDialog = new AnimationChoice('Choose a Mesh Resource', $labels,
            fn (string $key) => $this->editLodDistance($node, $meshes[$key], $index, $distance));
    }

    private function editLodDistance(MeshInstance3D $node, Mesh $mesh, ?int $index, float $distance): void
    {
        $this->pathDialog = AnimationUi::numericField('LOD Start Distance', 'Camera distance in world units', $distance,
            function (float $distance) use ($node, $mesh, $index): void {
                if ($distance <= 0.0) {
                    throw new RuntimeException('Choose a positive start distance.');
                }
                $levels = $node->lods();
                foreach ($levels as $i => [$existing]) {
                    if ($index !== $i && $existing === $distance) {
                        throw new RuntimeException('A level already starts at this distance.');
                    }
                }
                $levels[$index ?? count($levels)] = [$distance, $mesh];
                $this->applyLods($node, $levels);
            });
    }

    private function applyLods(MeshInstance3D $node, array $levels): void
    {
        $before = $node->lods();
        $node->setLods($levels);
        $after = $node->lods();
        if ($before !== $after) {
            $this->recordEdit(new SceneEdit(fn () => $node->setLods($before), fn () => $node->setLods($after)));
        }
        $this->editLods($node);
    }

    private static function toolVector(string $text): Vec3
    {
        try {
            return VisualRule::vector($text);
        } catch (InvalidArgumentException $error) {
            throw new RuntimeException($error->getMessage(), previous: $error);
        }
    }

    private static function formatVector(Vec3 $vector): string
    {
        return implode(', ', array_map(AnimationUi::number(...), [$vector->x, $vector->y, $vector->z]));
    }

    private function editPhysicsQuery(?Entity $node): void
    {
        $scene = $this->activeScene();
        $origin = $node?->worldPosition() ?? $scene->cameraPosition;
        $this->physicsGuide = null;
        $fields = [
            'shape' => ['Query', 'ray', ['ray' => 'Ray Cast', 'box' => 'Box Cast', 'overlap' => 'Box Overlap']],
            'origin' => ['World Origin', self::formatVector($origin), 'X, Y and Z'],
            'motion' => ['Cast Offset', '0, -6, 0', 'World offset X, Y and Z'],
            'extent' => ['Box Half Extents', '0.5, 0.5, 0.5', 'Positive X, Y and Z half sizes'],
            'mask' => ['Collision Mask', (string) CollisionObject3D::ALL_LAYERS, '32-bit collision mask'],
            'areas' => ['Include Areas', 'no', ['no' => 'No', 'yes' => 'Yes']],
        ];
        $this->pathDialog = new ToolForm('Physics Queries', $fields, function (array $set) use ($scene, $node): string {
            $start = self::toolVector($set['origin']);
            $motion = $set['shape'] === 'overlap' ? new Vec3() : self::toolVector($set['motion']);
            $mask = filter_var($set['mask'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => CollisionObject3D::ALL_LAYERS]]);
            if ($mask === false) {
                throw new RuntimeException('Enter a 32-bit collision mask.');
            }
            $query = $scene->physicsQueries();
            $exclude = $node instanceof CollisionObject3D ? [$node] : [];
            $areas = $set['areas'] === 'yes';
            $box = null;
            $end = $start + $motion;
            if ($set['shape'] !== 'ray') {
                $extent = self::toolVector($set['extent']);
                if (min($extent->x, $extent->y, $extent->z) <= 0.0) {
                    throw new RuntimeException('Use positive box half extents.');
                }
                $box = new Bounds3D($start - $extent, $start + $extent);
            }
            if ($set['shape'] === 'overlap') {
                $hits = $query->overlapBox($box, $mask, $exclude, $areas);
                $this->physicsGuide = [$start, $start, $box, null, null, null];
                $labels = array_map(static fn (Entity $hit): string => $hit->name, $hits);
                return count($hits) . ' overlaps' . ($labels === [] ? '' : "\n" . implode(', ', $labels));
            }
            $hit = $box === null ? $query->raycast($start, $end, $mask, $exclude, $areas)
                : $query->castBox($box, $motion, $mask, $exclude, $areas);
            $this->physicsGuide = [$start, $end, $box, $box?->translated($motion * ($hit?->fraction ?? 1.0)), $hit?->position, $hit?->normal];
            return $hit === null ? 'No collision' : 'Hit ' . $hit->collider->name
                . "\nPosition " . self::formatVector($hit->position) . "\nNormal " . self::formatVector($hit->normal);
        }, 'Test', docked: true);
    }

    private function editTriggers(Area3D $area): void
    {
        $this->pathDialog = new AreaTriggerEditor($this->active->scene, $area, function (array $connections) use ($area): void {
            $before = $area->triggerConnections();
            $record = static fn (AreaTriggerConnection $connection): array => $connection->record();
            if (array_map($record, $before) === array_map($record, $connections)) {
                return;
            }
            $area->setTriggerConnections($connections);
            $this->recordEdit(new SceneEdit(
                fn () => $area->setTriggerConnections($before),
                fn () => $area->setTriggerConnections($connections),
            ));
        });
    }

    private function editMaterial(Entity $node): void
    {
        $this->materialEditor = new MaterialEditor(
            $node->material,
            fn (?Material3D $material) => $this->setMaterial($node, $material),
            fn (Material3D $material) => $this->materialClipboard = $material,
            fn (): ?Material3D => $this->materialClipboard,
            $this->project?->directory ?? (getcwd() ?: __DIR__),
        );
    }

    private function setMaterial(Entity $node, ?Material3D $material): void
    {
        $before = $node->material;
        if ($material === $before) {
            return;
        }
        $apply = function (?Material3D $next) use ($node): void {
            $node->material = $next;
            $this->selectObject($node);
        };
        $apply($material);
        $this->recordEdit(new SceneEdit(fn () => $apply($before), fn () => $apply($material)));
    }

    /** @return list<array{MeshInstance3D, ?StaticBody3D}> */
    private function meshColliders(?Entity $root): array
    {
        if ((!$root instanceof MeshInstance3D && !$root instanceof Node3D) || $root->originScene !== null) {
            return [];
        }
        $targets = [];
        foreach ($this->active->scene->subtree($root) as $node) {
            if ($node->originScene !== null) {
                continue;
            }
            if ($node instanceof MeshInstance3D) {
                $targets[spl_object_id($node)] = [$node, null];
            } elseif ($node instanceof StaticBody3D && $node->mesh === null && ($parent = $node->parent()) instanceof MeshInstance3D
                && $node->collisionMesh === $parent->mesh && isset($targets[spl_object_id($parent)])) {
                $targets[spl_object_id($parent)][1] ??= $node;
            }
        }
        return array_values($targets);
    }

    private function collisionLabel(?Entity $node): ?string
    {
        $targets = $this->meshColliders($node);
        if ($targets === []) {
            return null;
        }
        $shape = $targets[0][1]?->collisionShape;
        foreach ($targets as [, $body]) {
            if ($body?->collisionShape !== $shape) {
                return 'Collision / Mixed';
            }
        }
        return match ($shape) {
            CollisionShape::Box => 'Collision / Box',
            CollisionShape::Mesh => 'Collision / Match Mesh',
            null => 'Add Collision',
        };
    }

    private function chooseCollision(Entity $selected): void
    {
        $this->pathDialog = new AnimationChoice('Static Collision', ['box' => 'Box', 'mesh' => 'Match Mesh'],
            fn (string $value) => $this->applyCollision($selected, CollisionShape::from($value)));
    }

    private function applyCollision(Entity $selected, CollisionShape $shape): void
    {
        $scene = $this->active->scene;
        $changes = [];
        foreach ($this->meshColliders($selected) as [$mesh, $body]) {
            $before = $body?->collisionShape;
            if ($before === $shape) {
                continue;
            }
            $body ??= new StaticBody3D(name: $this->active->nextObjectName('Static Collision'), collisionMesh: $mesh->mesh, collisionShape: $shape);
            $changes[] = [$mesh, $body, $before];
        }
        if ($changes === []) {
            return;
        }
        $apply = function () use ($changes, $scene, $selected, $shape): void {
            foreach ($changes as [$mesh, $body, $before]) {
                if ($before === null) {
                    $scene->add($body);
                    $scene->reparent($body, $mesh);
                }
                $body->collisionShape = $shape;
            }
            $this->selectObject($selected);
        };
        $apply();
        $this->recordEdit(new SceneEdit(function () use ($changes, $scene, $selected): void {
            foreach ($changes as [, $body, $before]) {
                if ($before === null) {
                    $scene->remove($body);
                } else {
                    $body->collisionShape = $before;
                }
            }
            $this->selectObject($selected);
        }, $apply));
    }

    private function editAnimation(Entity $node): void
    {
        if ($node instanceof AnimationPlayer || $node instanceof AnimationTree) {
            $origins = new SplObjectStorage();
            try {
                $preview = (new SceneComposer($this->projectScenes()))->materialize($this->active->name, $origins);
            } catch (RuntimeException $exception) {
                $this->notice = $exception->getMessage();
                return;
            }
            $preview->showGrid = $this->active->scene->showGrid;
            foreach ($origins as $copy) {
                if ($origins[$copy] !== $node) {
                    continue;
                }
                if ($node instanceof AnimationPlayer && $copy instanceof AnimationPlayer) {
                    $this->timeline = new AnimationTimeline($preview, $copy,
                        fn (array $definition, array $names) => $this->applyTimeline($node, $definition, $names));
                    return;
                }
                if ($node instanceof AnimationTree && $copy instanceof AnimationTree) {
                    $this->animationGraph = new AnimationGraphEditor($preview, $copy, function (array $after) use ($node): void {
                        $before = $node->definition();
                        if ($after !== $before) {
                            $node->configure($after);
                            $this->recordEdit(new SceneEdit(fn () => $node->configure($before), fn () => $node->configure($after)));
                        }
                    });
                    return;
                }
            }
            $this->notice = 'Could not find ' . $node->name . ' in its preview scene.';
        } elseif ($node instanceof Bone3D) {
            $before = $node->rest();
            $after = $node->pose();
            if ($before !== $after) {
                $node->setRest($after);
                $this->recordEdit(new SceneEdit(fn () => $node->setRest($before), fn () => $node->setRest($after)));
            }
            $this->notice = 'Captured the rest pose of ' . $node->name . '.';
        }
    }

    private function editOverlay(CanvasLayer $layer): void
    {
        $scenes = $this->projectScenes();
        try {
            $scene = (new SceneComposer($scenes))->materialize($this->active->name);
        } catch (RuntimeException $error) {
            $this->notice = $error->getMessage();
            return;
        }
        $this->overlayEditor = new OverlayEditor($scene, $layer, array_column($scenes, 'name'),
            function (array $after) use ($layer): void {
                $before = $layer->definition();
                if ($before !== $after) {
                    $layer->configure($after);
                    $this->recordEdit(new SceneEdit(fn () => $layer->configure($before), fn () => $layer->configure($after)));
                }
            });
    }

    private function editAudio(AudioStreamPlayer $node, string $action): void
    {
        switch ($action) {
            case 'stream':
                $this->chooseAudioFile($node);
                break;
            case 'clear':
                $this->setAudioProperty($node, 'streamPath', null);
                break;
            case 'bus':
                $names = array_keys($this->audioBuses->definition());
                $this->pathDialog = new AnimationChoice('Choose Audio Bus', array_combine($names, $names),
                    fn (string $bus) => $this->setAudioProperty($node, 'bus', $bus), current: $node->bus);
                break;
            case 'autoplay':
            case 'loop':
                $this->setAudioProperty($node, $action, !$node->{$action});
                break;
        }
    }

    private function chooseAudioFile(AudioStreamPlayer $node): void
    {
        $directory = $this->project?->directory ?? (getcwd() ?: __DIR__);
        $assign = fn (string $path) => $this->setAudioProperty($node, 'streamPath', AudioFile::existing($path, $directory));
        $notice = '';
        if (MacFilePicker::isAvailable()) {
            try {
                $path = MacFilePicker::choose('Choose an audio file', $directory);
                if ($path !== null) {
                    $assign($path);
                }
                return;
            } catch (RuntimeException $error) {
                $notice = $error->getMessage();
            }
        }
        $this->pathDialog = new TextDialog('Choose Audio File', AudioFile::formats(), 'Assign', $assign,
            path: $node->streamPath ?? '', notice: $notice);
    }

    private function setAudioProperty(AudioStreamPlayer $node, string $property, string|bool|null $value): void
    {
        $before = $node->{$property};
        if ($before === $value) {
            return;
        }
        $apply = function (string|bool|null $next) use ($node, $property): void {
            $node->{$property} = $next;
            $this->selectObject($node);
        };
        $apply($value);
        $this->recordEdit(new SceneEdit(fn () => $apply($before), fn () => $apply($value)));
    }

    /** @param array<string, string> $names Original clip name to current clip name. */
    private function applyTimeline(AnimationPlayer $player, array $after, array $names): void
    {
        $before = $player->definition();
        $changedNames = [];
        foreach (array_keys($before['clips']) as $name) {
            if (($names[$name] ?? null) !== (string) $name) {
                $changedNames[$name] = $names[$name] ?? null;
            }
        }
        if ($before === $after && $changedNames === []) {
            return;
        }
        // Validate every affected definition before changing the authored scene.
        (clone $player)->configure($after);
        $trees = $changedNames === [] ? [] : $this->timelineDependents($player, $changedNames);
        $apply = function (array $definition, int $version) use ($player, $trees): void {
            $player->configure($definition);
            foreach ($trees as [$tree, $previous, $next]) {
                $tree->configure($version === 0 ? $previous : $next);
            }
            $this->selectObject($player);
        };
        $apply($after, 1);
        $this->recordEdit(new SceneEdit(fn () => $apply($before, 0), fn () => $apply($after, 1)));
    }

    /** @return list<array{AnimationTree, array, array}> */
    private function timelineDependents(AnimationPlayer $player, array $changedNames): array
    {
        $scenes = $this->projectScenes();
        $composer = new SceneComposer($scenes);
        $targets = $changes = [];
        foreach ($scenes as ['name' => $name]) {
            $origins = new SplObjectStorage();
            $resolved = $composer->materialize($name, $origins);
            foreach ($resolved->entities() as $copy) {
                if (!$copy instanceof AnimationTree) {
                    continue;
                }
                $original = $origins[$copy];
                $id = spl_object_id($original);
                $before = $original->definition();
                $target = $resolved->findNode($before['player'], $copy->parent());
                $matches = $target instanceof AnimationPlayer && $origins[$target] === $player;
                $targets[$id][$matches ? 'player' : 'other'] = true;
                if (!$matches || isset($changes[$id])) {
                    continue;
                }
                $after = $before;
                $remap = static function (string $clip) use ($changedNames, $original): string {
                    if (!array_key_exists($clip, $changedNames)) {
                        return $clip;
                    }
                    return $changedNames[$clip] ?? throw new RuntimeException($original->name . ' still uses ' . $clip . '. Reassign it in the graph first.');
                };
                foreach ($before['states'] as $state => $value) {
                    if (is_string($value)) {
                        $after['states'][$state] = $remap($value);
                    } else {
                        foreach ($value as $point => [, $clip]) {
                            $after['states'][$state][$point][1] = $remap($clip);
                        }
                    }
                }
                if ($after !== $before) {
                    (clone $original)->configure($after);
                    $changes[$id] = [$original, $before, $after];
                }
            }
        }
        foreach ($changes as $id => [$tree]) {
            if (isset($targets[$id]['other']) || !$this->active->scene->contains($tree)) {
                throw new RuntimeException($tree->name . ' uses this clip across scene links. Reassign it in the graph first.');
            }
        }
        return array_values($changes);
    }

    private function addMesh(Mesh $mesh, string $name, bool $recordHistory = true, ?Vec3 $placement = null, ?Entity $parent = null): Entity
    {
        if ($recordHistory) {
            $this->finishPointerGesture();
        }

        $entity = new MeshInstance3D($mesh, $this->active->nextObjectName($name));
        if ($parent === null) {
            $entity->position = $placement === null ? $this->availableMeshPosition($mesh)
                : $this->placeModel($placement, new Bounds3D(new Vec3(...$mesh->minimum), new Vec3(...$mesh->maximum)));
        }
        $this->addEntity($entity, $recordHistory, $parent);

        return $entity;
    }

    private function placeModel(Vec3 $placement, Bounds3D $bounds): Vec3
    {
        $offset = new Vec3(0, -$bounds->minimum->y, 0);
        $gridStep = $this->toolbar->gridSnapStep();
        $objects = $this->toolbar->objectSnapEnabled();
        if ($gridStep !== null || $objects) {
            $snap = new PositionSnap($this->active->scene, $gridStep, $objects);
            $placement = $snap->snap($placement, Bounds3D::AXES, $objects ? $bounds->translated($offset) : null);
        }
        return $placement + $offset;
    }

    private function availableMeshPosition(Mesh|Bounds3D $geometry, float $lift = 0.0): Vec3
    {
        $bounds = $geometry instanceof Mesh ? new Bounds3D(new Vec3(...$geometry->minimum), new Vec3(...$geometry->maximum)) : $geometry;
        do {
            $slot = $this->active->nextSlot++;
            $ground = new Vec3([0.0, 3.0, -3.0][$slot % 3], -$bounds->minimum->y, -3.0 * intdiv($slot, 3));
            $position = $ground + new Vec3(0.0, $lift, 0.0);
        } while ($this->isOccupied($bounds->translated($position)) || ($lift > 0.0 && $this->isOccupied($bounds->translated($ground))));

        return $position;
    }

    private function addEntity(Entity $entity, bool $recordHistory = true, ?Entity $parent = null): void
    {
        $scene = $this->activeScene();
        $scene->add($entity);
        if ($parent !== null) {
            $scene->reparent($entity, $parent);
        }
        if ($recordHistory) {
            $index = iterator_count($scene->entities()) - 1;
            $transform = TransformSnapshot::capture($entity);
            $this->recordEdit(new SceneEdit(
                fn () => $this->removeEntity($entity),
                function () use ($scene, $entity, $index, $parent, $transform): void {
                    if ($entity instanceof SceneInstance3D) {
                        $this->checkInstanceSource($entity->sourceScene);
                    }
                    $scene->add($entity, $index);
                    if ($parent !== null) {
                        $scene->reparent($entity, $parent);
                    }
                    $this->applyTransform($entity, $transform);
                },
            ));
        }
    }

    private function chooseAsset(?Entity $parent = null, bool $skinned = false): void
    {
        $directory = $this->project?->directory ?? (getcwd() ?: __DIR__);
        $notice = '';
        $title = $skinned ? 'Import Skinned Mesh' : 'Import Asset';
        $formats = $skinned ? 'glTF, GLB, DAE or BLEND' : 'OBJ, glTF, GLB, DAE, FBX, BLEND, MTL or XCF';
        if (MacFilePicker::isAvailable()) {
            try {
                $path = MacFilePicker::choose($title . ' / ' . $formats, $directory);
                if ($path !== null) {
                    $this->importAsset($path, $parent, $skinned);
                }
                return;
            } catch (RuntimeException $error) {
                $notice = $error->getMessage();
            }
        }
        $this->pathDialog = new TextDialog($title, $formats, 'Import',
            fn (string $path) => $this->importAsset(AssetPath::absolute($path, $directory), $parent, $skinned), notice: $notice);
    }

    private function importAsset(string $path, ?Entity $parent = null, bool $skinned = false): void
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($skinned && !in_array($extension, ['gltf', 'glb', 'dae', 'blend'], true)) {
            throw new RuntimeException('Choose a glTF, GLB, DAE, or BLEND model with a skinned mesh.');
        }
        if (in_array($extension, self::MODEL_EXTENSIONS, true)) {
            $this->importPaths([$path], parent: $parent, skinned: $skinned);
        } elseif ($extension === 'mtl' || $extension === 'xcf') {
            $this->assignSurfaceAsset($path, $this->active->selected, $extension === 'mtl');
        } else {
            throw new RuntimeException('Choose a model, MTL material, or XCF texture.');
        }
    }

    /** @param list<string> $paths */
    private function importPaths(array $paths, ?Vec3 $placement = null, ?Entity $parent = null, bool $skinned = false): void
    {
        $this->toolbar->closeMenu();
        $imported = 0;
        $error = null;
        foreach ($paths as $path) {
            try {
                $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                if ($extension === 'obj') {
                    $warning = $this->importObj($path, $placement, $parent);
                    $error ??= $warning;
                } elseif (in_array($extension, self::MODEL_EXTENSIONS, true)) {
                    $root = new Node3D($this->active->nextObjectName(basename($path)));
                    if (in_array($extension, ['dae', 'fbx', 'blend'], true)) {
                        $directory = $this->project?->directory ?? (getcwd() ?: __DIR__);
                        ['nodes' => $nodes, 'bounds' => $bounds, 'warning' => $warning] = AssimpImporter::load($path, $directory, $root);
                        $error ??= $warning;
                    } else {
                        ['nodes' => $nodes, 'bounds' => $bounds] = GltfImporter::loadBranch($path, $root, includeRig: $skinned);
                    }
                    if ($skinned && array_filter($nodes, static fn (array $entry): bool => $entry[0] instanceof SkinnedMesh3D) === []) {
                        throw new RuntimeException('This model has no skinned mesh.');
                    }
                    if ($placement !== null) {
                        $root->position = $bounds === null ? $placement : $this->placeModel($placement, $bounds);
                    }
                    $this->addBranch($root, $nodes, $parent);
                } else {
                    throw new RuntimeException('Choose an OBJ, glTF, GLB, DAE, FBX, or BLEND file.');
                }
            } catch (RuntimeException | InvalidArgumentException $exception) {
                $error ??= $exception->getMessage();
                continue;
            }
            ++$imported;
        }
        $this->notice = $imported > 0 ? "$imported model files imported" : 'Model import failed';
        if ($error !== null) {
            $this->notice .= " / $error";
        }
    }

    private function importObj(string $path, ?Vec3 $placement = null, ?Entity $parent = null): ?string
    {
        ['parts' => $parts, 'warning' => $warning] = ObjImporter::loadModel($path, $this->importTexturePath(...));
        $fileName = basename($path);
        if (count($parts) === 1) {
            $part = $parts[0];
            $node = $this->addMesh($part['mesh'], $fileName, placement: $placement, parent: $parent);
            $node->material = $part['material'];
            $this->selectObject($node);
            return $warning;
        }

        $root = new Node3D($this->active->nextObjectName($fileName));
        $branch = [[$root, null]];
        $minimum = [INF, INF, INF];
        $maximum = [-INF, -INF, -INF];
        foreach ($parts as $index => ['name' => $name, 'mesh' => $mesh, 'material' => $material]) {
            $label = trim(str_replace(['/', '\\', "\0"], '-', $name));
            $label = in_array($label, ['', '.', '..'], true) ? 'Mesh' : $label;
            $node = new MeshInstance3D($mesh, $label . ' ' . ($index + 1));
            $node->material = $material;
            $branch[] = [$node, $root];
            for ($axis = 0; $axis < 3; ++$axis) {
                $minimum[$axis] = min($minimum[$axis], $mesh->minimum[$axis]);
                $maximum[$axis] = max($maximum[$axis], $mesh->maximum[$axis]);
            }
        }
        $bounds = new Bounds3D(new Vec3(...$minimum), new Vec3(...$maximum));
        if ($parent === null) {
            $root->position = $placement === null ? $this->availableMeshPosition($bounds) : $this->placeModel($placement, $bounds);
        }
        $this->addBranch($root, $branch, $parent);
        return $warning;
    }

    /** @param list<string> $paths */
    private function dropFiles(array $paths, float $x, float $y, bool $fromPanel): void
    {
        $fileSystem = $this->sceneSidebar->fileSystem();
        if ($fileSystem->capturesPointer($x, $y)) {
            if (!$fromPanel) {
                $this->notice = $fileSystem->copyDroppedFiles($paths, $x, $y);
            }
            return;
        }
        $view = $this->viewportAt($x, $y);
        $modelPaths = [];
        $otherPaths = [];
        $hasObj = false;
        foreach ($paths as $path) {
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (in_array($extension, self::MODEL_EXTENSIONS, true)) {
                $modelPaths[] = $path;
                $hasObj = $hasObj || $extension === 'obj';
            } else {
                $otherPaths[] = $path;
            }
        }
        if ($modelPaths !== []) {
            if ($fromPanel && ($view === null || $this->isPreview($view))) {
                $this->notice = 'Drop models into a scene viewport.';
            } else {
                $placeAtCursor = $fromPanel || $this->toolbar->gridSnapEnabled() || $this->toolbar->objectSnapEnabled();
                $placement = $placeAtCursor && $view !== null && !$this->isPreview($view) ? self::dropPosition($view, $x, $y) : null;
                $this->importPaths($modelPaths, $placement);
            }
        }
        foreach ($otherPaths as $path) {
            if ($hasObj && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'mtl') {
                continue;
            }
            try {
                $this->useDroppedAsset($path, $x, $y, $view);
            } catch (RuntimeException $error) {
                $this->notice = $error->getMessage();
            }
        }
    }

    private static function dropPosition(ViewportProjection $view, float $x, float $y): ?Vec3
    {
        [$origin, $direction] = $view->ray($x, $y);
        $axis = Bounds3D::AXES[$view->kind->gridNormalAxis()];
        if (abs($direction->{$axis}) < 1e-6) {
            return null;
        }
        $fraction = -$origin->{$axis} / $direction->{$axis};
        return $fraction >= 0.0 && $fraction <= 1.0 ? $origin + $direction * $fraction : null;
    }

    private function useDroppedAsset(string $path, float $x, float $y, ?ViewportProjection $view): void
    {
        if (!is_file($path)) {
            throw new RuntimeException(is_dir($path) ? 'Drop folders into FileSystem to copy them.'
                : 'Could not read ' . basename($path) . '.');
        }
        $lighting = $this->active->scene->lighting;
        if ($lighting !== null && $this->inspector->acceptsSkyImageDrop($x, $y)) {
            $this->setSkyImage($lighting, $path);
            $this->notice = 'Sky image - ' . basename($path);
            return;
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($extension === 'hdr') {
            throw new RuntimeException('Drop an HDR image onto the image field under Lighting - Sky.');
        }
        $material = $extension === 'mtl';
        $image = in_array($extension, ['png', 'jpg', 'jpeg', 'bmp', 'gif', 'xcf'], true);
        $audio = AudioFile::supports($path);
        if (!$image && !$material && !$audio && $extension !== 'php') {
            throw new RuntimeException('Use a model, material, image, audio file, or PHP script here.');
        }
        $target = $this->sceneSidebar->objectAt($x, $y, count($this->scenes), $this->active);
        if ($this->inspector->acceptsAssetDrop($x, $y)) {
            $target = $this->active->selected;
        }
        if ($view !== null && !$this->isPreview($view)) {
            $target = $this->pickObject($view, $x, $y, meshOnly: $image || $material);
        }
        if ($image || $material) {
            $this->assignSurfaceAsset($path, $target, $material);
            return;
        }
        if ($target?->originScene !== null) {
            throw new RuntimeException('Edit this node in ' . $target->originScene . '.');
        }
        $directory = $this->project?->directory ?? (getcwd() ?: __DIR__);
        if ($audio) {
            $file = AudioFile::existing($path, $directory);
            if ($target instanceof AudioStreamPlayer) {
                $this->setAudioProperty($target, 'streamPath', $file);
            } elseif ($view !== null && !$this->isPreview($view)) {
                $target = new AudioStreamPlayer($this->active->nextObjectName(basename($file)));
                $target->streamPath = $file;
                $target->autoplay = true;
                $this->addEntity($target);
                $this->selectObject($target);
            } else {
                throw new RuntimeException('Drop audio onto an audio node or into the viewport.');
            }
            $this->notice = 'Assigned ' . basename($file) . ' to ' . $target->name . '.';
            return;
        }
        if ($target === null) {
            throw new RuntimeException('Drop a PHP node script onto a node.');
        }
        $file = NodeScriptPath::existing($path, $directory);
        if ($this->project !== null && $file === realpath($this->project->scriptPath())) {
            throw new RuntimeException('Open the project frame script through Project - Edit game.php.');
        }
        $source = @file_get_contents($file);
        if ($source === false) {
            throw new RuntimeException('Cannot read script file.');
        }
        PhpSource::check($source);
        $this->editNodeScript($target, null, $file);
        $this->notice = 'Attached ' . basename($file) . ' to ' . $target->name . '.';
    }

    private function importTexturePath(string $path): string
    {
        return ImportedTexture::fromPath($path, $this->project?->directory ?? (getcwd() ?: __DIR__));
    }

    private function assignSurfaceAsset(string $path, ?Entity $target, bool $material): void
    {
        if ($target === null || $target->mesh === null) {
            throw new RuntimeException('Select a mesh or drop the file onto a mesh or its Inspector.');
        }
        if ($target->originScene !== null) {
            throw new RuntimeException('Edit this node in ' . $target->originScene . '.');
        }
        if ($material) {
            $this->assignMaterialLibrary($path, $target);
            return;
        }

        $texture = $this->importTexturePath(realpath($path) ?: $path);
        $before = $target->material ?? new Material3D(albedo: [1.0, 1.0, 1.0]);
        if ($before->albedoTexturePath !== $texture) {
            TextureImage::load($texture);
            $this->setMaterial($target, new Material3D(
                $before->albedo, $before->roughness, $before->metallic, $before->emission,
                $before->shaderSource, $before->visualShader, $texture, $before->albedoTextureClamp, $before->albedoUvTransform,
            ));
        }
        $this->notice = 'Assigned ' . basename($path) . ' to ' . $target->name . '.';
    }

    private function assignMaterialLibrary(string $path, Entity $target): void
    {
        ['materials' => $materials, 'warning' => $warning] = ObjMaterialLibrary::loadFile($path, $this->importTexturePath(...));
        if ($materials === []) {
            throw new RuntimeException($warning ?? 'The MTL file has no materials.');
        }
        $assign = function (string $name) use ($target, $materials, $warning): void {
            $material = ObjMaterialLibrary::surface($materials[$name]);
            if ($material->albedoTexturePath !== null) {
                TextureImage::load($material->albedoTexturePath);
            }
            $this->setMaterial($target, $material);
            $this->notice = 'Assigned ' . $name . ' to ' . $target->name . '.' . ($warning === null ? '' : ' / ' . $warning);
        };
        if (count($materials) === 1) {
            $assign((string) array_key_first($materials));
        } else {
            $names = array_map(strval(...), array_keys($materials));
            $this->pathDialog = new AnimationChoice('Choose MTL Material', array_combine($names, $names), $assign);
        }
    }

    public function update(Input $input, float $deltaTime): void
    {
        if ($input->wasPressed(GLFW_KEY_F3)) {
            $this->profilerVisible = !$this->profilerVisible;
        }
        $window = $input->viewportSize();
        [$width, $height] = $window;
        if ($this->exitDialog !== null) {
            $dialog = $this->exitDialog;
            if ($dialog->update($input, $width, $height) && $this->exitDialog === $dialog) {
                $this->exitDialog = null;
            }
            if ($this->runtime === null) {
                $this->layout($width, $height);
                $this->updateProjections($window);
            }
        } elseif ($this->runtime !== null) {
            $this->updateRuntime($input, $deltaTime);
            if ($this->runtime === null) {
                $this->layout($width, $height);
                $this->updateProjections($window);
            }
        } elseif ($this->overlayEditor !== null) {
            if ($this->overlayEditor->update($input, $width, $height)) {
                $this->overlayEditor = null;
                $this->layout($width, $height);
                $this->updateProjections($window);
            }
        } elseif ($this->materialEditor !== null) {
            if ($this->materialEditor->update($input, $width, $height)) {
                $this->materialEditor = null;
            }
            $this->layout($width, $height);
            $this->updateProjections($window);
        } elseif ($this->timeline !== null) {
            if ($this->timeline->update($input, $deltaTime, $width, $height)) {
                $this->timeline = null;
                $this->layout($width, $height);
                $this->updateProjections($window);
            }
        } elseif ($this->animationGraph !== null) {
            if ($this->animationGraph->update($input, $deltaTime, $width, $height)) {
                $this->animationGraph = null;
                $this->layout($width, $height);
                $this->updateProjections($window);
            }
        } elseif ($this->phpEditor !== null) {
            if ($this->phpEditor->update($input, $width, $height)) {
                $this->phpEditor = null;
            }
            $this->layout($width, $height);
            $this->updateProjections($window);
        } elseif ($this->pathDialog !== null) {
            $dialog = $this->pathDialog;
            if ($dialog->update($input, $width, $height) && $this->pathDialog === $dialog) {
                $this->pathDialog = null;
                $this->physicsGuide = null;
            }
            $this->layout($width, $height);
            $this->updateProjections($window);
        } elseif ($input->wasPressed(GLFW_KEY_ESCAPE)) {
            if ($this->filePress !== null || $this->sceneSidebar->hasNodePress() || $this->sceneSidebar->isResizing()) {
                $this->finishPointerGesture();
            } elseif ($this->inspector->isEditing()) {
                $this->inspector->cancelEdit();
            } elseif ($this->choosingInstance) {
                $this->choosingInstance = false;
                $this->notice = '';
            } elseif ($this->choosingParent) {
                $this->chooseParent();
            } elseif (!$this->toolbar->dismissGridSizeMenu()) {
                $this->requestExit($input);
            }
        } else {
            $this->updateEditor($input, $deltaTime, $window);
        }
        if ($this->overlayEditor !== null) {
            $this->views = [$this->overlayEditor->viewport($window)];
        } elseif ($this->timeline !== null) {
            $this->views = [$this->timeline->viewport($window)];
        } elseif ($this->animationGraph !== null) {
            $viewport = $this->animationGraph->viewport($window);
            $this->views = $viewport === null ? [] : [$viewport];
        } elseif ($this->runtime !== null) {
            $scene = $this->runtime->scene();
            $bounds = new ViewportBounds(0, 0, $width, $height, $window);
            $this->views = [ViewportProjection::perspective($scene, $bounds, $scene->activeCamera())];
        }
        $this->updateWindowTitle($input);
    }

    /** @param array{int, int, int, int} $window */
    private function updateEditor(Input $input, float $deltaTime, array $window): void
    {
        [$width, $height] = $window;
        $fileSystem = $this->sceneSidebar->fileSystem();
        $this->layout($width, $height);
        $this->updateProjections($window);
        [$this->cursorX, $this->cursorY] = $input->cursorPosition();
        $this->toolbar->movePointer($this->cursorX, $this->cursorY);

        $focused = $input->isFocused();
        if ($focused && !$this->sceneSidebar->isResizing() && $input->scrollY() !== 0.0) {
            if ($this->toolbar->capturesPointer()) {
                $this->toolbar->scroll($input->scrollY());
            } elseif ($this->sceneSidebar->capturesPointer($this->cursorX, $this->cursorY)) {
                $this->sceneSidebar->handleScroll($this->cursorY, $input->scrollY(), count($this->scenes), $this->active);
            } else {
                $this->inspector->handleScroll($this->cursorX, $this->cursorY, $input->scrollY());
            }
        }
        if ($focused && $this->filePress === null && !$this->sceneSidebar->hasNodePress() && !$this->sceneSidebar->isResizing() && !$this->inspector->isEditing()
            && $this->drag === null && $this->navigateViews($input, $deltaTime)) {
            $this->updateProjections($window);
        }

        if (!$focused) {
            $fileSystem->cancelClick();
            $this->finishPointerGesture();
        }

        foreach ($input->events() as $event) {
            if (isset($event['paths'])) {
                // A drop from the file manager can arrive before the window regains focus.
                $fileSystem->cancelClick();
                $this->dropFiles($event['paths'], $event['x'] ?? $this->cursorX, $event['y'] ?? $this->cursorY, fromPanel: false);
                $this->layout($width, $height);
                $this->updateProjections($window);
                continue;
            }
            if (!$focused) {
                continue;
            }
            if (($event['button'] ?? null) === GLFW_MOUSE_BUTTON_RIGHT && $event['action'] === GLFW_PRESS
                && $this->sceneSidebar->capturesTree($event['x'], $event['y'])) {
                $this->inspector->commitEdit();
                $this->finishPointerGesture();
                $fileSystem->cancelClick();
                $this->openSceneContextMenu($event['x'], $event['y']);
                $this->layout($width, $height);
                $this->updateProjections($window);
                return;
            }
            if ($this->inspector->handleInput($event, $input)) {
                $this->updateProjections($window);
                continue;
            }
            if (isset($event['key'])) {
                $this->handleShortcut($event['key'], $event['modifiers']);
                if ($this->runtime !== null || $this->pathDialog !== null) {
                    return;
                }
                $this->updateProjections($window);
                continue;
            }
            if (($event['button'] ?? null) !== GLFW_MOUSE_BUTTON_LEFT) {
                continue;
            }

            ['action' => $action, 'x' => $x, 'y' => $y] = $event;

            if ($action === GLFW_RELEASE) {
                if ($this->sceneSidebar->isResizing()) {
                    $this->sceneSidebar->resizeTo($x);
                    $this->sceneSidebar->finishResize();
                    $this->layout($width, $height);
                    $this->updateProjections($window);
                    continue;
                }
                if ($this->sceneSidebar->releaseNode($x, $y, count($this->scenes), $this->active)) {
                    $this->layout($width, $height);
                    $this->updateProjections($window);
                    continue;
                }
                if ($this->filePress !== null) {
                    [$path, $startX, $startY, $dragged] = $this->filePress;
                    $this->filePress = null;
                    if (hypot($x - $startX, $y - $startY) >= self::LOOK_DRAG_THRESHOLD) {
                        $fileSystem->cancelClick();
                        $this->dropFiles([$path], $x, $y, fromPanel: true);
                        $this->layout($width, $height);
                        $this->updateProjections($window);
                    } elseif (!$dragged && $fileSystem->releaseFile($path, $x, $y, $event['time'])) {
                        $this->openProjectPhpFile($path);
                        if ($this->phpEditor !== null) {
                            return;
                        }
                    }
                    continue;
                }
                $this->inspector->dragTo($x);
                $this->updatePointer($x, $y, $window);
                $view = $this->viewportAt($x, $y);
                if ($this->viewportPress !== null && $this->lookCursor === null && $view?->kind === $this->focusedView) {
                    $this->selectObject($this->pickObject($view, $x, $y));
                    $this->layout($width, $height);
                }
                $this->finishPointerGesture();
            } elseif ($action === GLFW_PRESS) {
                $this->sceneRowFocused = false;
                $this->inspector->commitEdit();
                if (!$this->choosingParent && !$this->choosingInstance) {
                    $this->notice = '';
                }
                $this->finishPointerGesture();
                if ($this->toolbar->handlePress($x, $y, $this->canPreview(), $this->active->selected instanceof Camera, $input)) {
                    $fileSystem->cancelClick();
                    if ($this->exitDialog !== null || $this->runtime !== null || $this->pathDialog !== null || $this->phpEditor !== null) {
                        return;
                    }
                    $this->layout($width, $height);
                    $this->updateProjections($window);
                    continue;
                }
                $file = $fileSystem->fileAt($x, $y);
                if ($file === null) {
                    $fileSystem->cancelClick();
                }
                if ($this->sceneSidebar->handlePress($x, $y, count($this->scenes), $this->active,
                    allowDrag: !$this->choosingParent && !$this->choosingInstance)
                    || $this->inspector->handlePress($x, $y, $this->active->selected)) {
                    if ($file !== null && !$this->sceneSidebar->isResizing()) {
                        $this->filePress = [$file, $x, $y, false];
                    }
                    if ($this->pathDialog !== null || $this->phpEditor !== null || $this->materialEditor !== null
                        || $this->timeline !== null || $this->animationGraph !== null || $this->overlayEditor !== null) {
                        return;
                    }
                    $this->layout($width, $height);
                    $this->updateProjections($window);
                    continue;
                }
                $view = $this->viewportAt($x, $y);
                if ($view !== null) {
                    $this->focusedView = $view->kind;
                    if (!$this->isPreview($view) && !$this->startGizmoDrag($view, $x, $y)) {
                        $this->viewportPress = [$x, $y];
                    }
                }
            }
        }

        if (!$focused || !$input->isMouseDown(GLFW_MOUSE_BUTTON_LEFT)) {
            $this->finishPointerGesture();
        } elseif ($this->sceneSidebar->isResizing()) {
            $this->sceneSidebar->resizeTo($this->cursorX);
            $this->layout($width, $height);
            $this->updateProjections($window);
        } elseif ($this->sceneSidebar->hasNodePress()) {
            $this->sceneSidebar->dragNodeTo($this->cursorX, $this->cursorY);
        } elseif ($this->filePress !== null) {
            [, $startX, $startY, $dragged] = $this->filePress;
            if (!$dragged && hypot($this->cursorX - $startX, $this->cursorY - $startY) >= self::LOOK_DRAG_THRESHOLD) {
                $this->filePress[3] = true;
                $fileSystem->cancelClick();
            }
        } else {
            $this->inspector->dragTo($this->cursorX);
            $this->updatePointer($this->cursorX, $this->cursorY, $window);
        }
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        $this->interfaceFont->attach($context);
        Hud::withTextRenderer($this->interfaceFont->draw(...), function () use ($context, $width, $height): void {
            $this->drawWorkspace($context, $width, $height);
            $this->exitDialog?->draw($context, $width, $height);
        });
    }

    private function drawWorkspace(VGContext $context, int $width, int $height): void
    {
        if ($this->overlayEditor !== null) {
            $this->overlayEditor->draw($context, $width, $height);
            return;
        }
        if ($this->timeline !== null) {
            $this->timeline->draw($context, $width, $height);
            return;
        }
        if ($this->animationGraph !== null) {
            $this->animationGraph->draw($context, $width, $height);
            return;
        }
        if ($this->materialEditor !== null) {
            $this->materialEditor->draw($context, $width, $height);
            return;
        }
        if ($this->phpEditor !== null) {
            $this->phpEditor->draw($context, $width, $height);
            return;
        }
        if ($this->runtime !== null) {
            Hud::withTextRenderer(null, fn () => $this->runtime->drawUi($context, $width, $height));
            if (!$this->runtimePaused && $this->runtime->hasVisibleOverlay()) {
                return;
            }
            $labels = ['stop' => 'Stop', 'pause' => $this->runtimePaused ? 'Resume' : 'Pause', 'step' => 'Step', 'profiler' => 'Profiler'];
            foreach (self::PLAY_BUTTONS as $action => $bounds) {
                AnimationUi::button($context, $bounds, $labels[$action], $action === 'profiler' && $this->profilerVisible,
                    $action !== 'step' || $this->runtimePaused);
            }
            return;
        }

        $selected = $this->active->selected;
        $preview = $this->active->previewCamera;
        $scene = $this->activeScene();
        $left = $scene->viewportLeftInset;
        $viewportWidth = $scene->viewportWidth($width);
        $toolbarHeight = $this->toolbar->height();

        foreach ($this->views as $view) {
            $this->drawViewport($context, $view);
        }

        $context->save();
        $context->scissor($left, $toolbarHeight, $viewportWidth, max(0, $height - $toolbarHeight));
        $context->translate($left, 0);
        if ($selected !== null && !$selected instanceof CanvasLayer && ($preview === null || $this->fourViews)) {
            Hud::drawSelectedTransform($context, $selected, $viewportWidth, $height);
        }
        if ($this->notice !== '') {
            $noticeTop = $toolbarHeight + 24 + ($left === 0 ? self::COLLAPSED_SCENE_BUTTON_OFFSET : 0);
            Hud::drawEditorNotice($context, $this->notice, $viewportWidth, $noticeTop);
        }
        $context->restore();
        $this->inspector->draw($context, $selected, $this->choosingParent);
        $this->sceneSidebar->draw($context, $this->scenes, $this->active, $this->cursorX, $this->cursorY, $this->sceneRowFocused);
        $this->toolbar->draw($context, $width, $this->fourViews, $preview !== null, $this->canPreview(), $selected instanceof Camera);
        if ($this->filePress !== null) {
            [$file, $startX, $startY] = $this->filePress;
            if (hypot($this->cursorX - $startX, $this->cursorY - $startY) >= self::LOOK_DRAG_THRESHOLD) {
                $name = basename($file);
                $labelWidth = min(244, $width - 8, strlen($name) * 8 + 18);
                $left = max(0, min((int) $this->cursorX + 12, $width - $labelWidth - 4));
                $top = max(0, min((int) $this->cursorY + 12, $height - 28));
                AnimationUi::rect($context, $left, $top, $labelWidth, 24, [47, 104, 169, 245], 4);
                AnimationUi::text($context, $name, $left + 8, $top + 7, $labelWidth - 14);
            }
        }
        $this->pathDialog?->draw($context, $width, $height);
    }

    private function drawViewport(VGContext $context, ViewportProjection $view): void
    {
        $bounds = $view->bounds;
        $preview = $this->isPreview($view);
        $focused = $this->focusedView === $view->kind;
        $context->save();
        $context->scissor($bounds->left, $bounds->top, $bounds->width, $bounds->height);

        if (!$preview) {
            $selected = $this->active->selected;
            if ($selected instanceof PhysicsBody3D) {
                $this->drawCollider($context, $view, $selected, [125, 183, 255, 255]);
            } elseif ($selected !== null && $selected->mesh !== null) {
                $this->drawOutline($context, $view, $selected);
            }
            foreach ($this->activeScene()->entities() as $node) {
                if ($node instanceof Area3D) {
                    $color = $node === $selected ? [127, 238, 185, 255] : [91, 182, 150, 185];
                    $this->drawCollider($context, $view, $node, $color);
                } elseif ($node instanceof Bone3D) {
                    $this->drawBone($context, $view, $node, $node === $selected);
                }
            }
            $this->drawCameras($context, $view);
            $this->drawPhysicsGuide($context, $view);
            if ($selected !== null && !$selected instanceof CanvasLayer && $selected->originScene === null) {
                $gizmo = new TransformGizmo($view, $selected, $this->toolbar->mode());
                $hover = $this->lookCursor !== null || $this->toolbar->capturesPointer()
                    || $this->viewportAt($this->cursorX, $this->cursorY) !== $view
                    ? null
                    : $gizmo->handleAt($this->cursorX, $this->cursorY);
                $gizmo->draw($context, ($focused ? $this->drag?->handle : null) ?? $hover);
            }
        }

        if ($this->fourViews) {
            $context->beginPath();
            $context->rect($bounds->left + 0.5, $bounds->top + 0.5, $bounds->width - 1, $bounds->height - 1);
            $context->strokeWidth(1);
            $context->strokeColori(...($focused ? [96, 153, 220, 255] : [63, 71, 83, 255]));
            $context->stroke();
        }

        $title = $preview ? $this->active->previewCamera->name : $view->kind->value;
        $labelLeft = $bounds->left + 7;
        $labelTop = $bounds->top + 7;
        if ($bounds->left === 0 && $bounds->top === $this->toolbar->height()) {
            $labelTop += self::COLLAPSED_SCENE_BUTTON_OFFSET;
        }
        $context->beginPath();
        $context->roundedRect($labelLeft, $labelTop, strlen($title) * 8 + 10, 20, 3);
        $context->fillColori(21, 28, 40, 230);
        $context->fill();
        Hud::drawBitmapText($context, $title, $labelLeft + 6, $labelTop + 5, 2);
        $context->restore();
    }

    private function drawCameras(VGContext $context, ViewportProjection $view): void
    {
        $aspect = $this->views[ViewportKind::Perspective->value]->bounds->aspect();
        foreach ($this->activeScene()->entities() as $entity) {
            if (!$entity instanceof Camera) {
                continue;
            }
            $origin = $view->project($entity->worldPosition());
            $selected = $entity === $this->active->selected;
            $color = $selected ? [255, 170, 59, 255] : [147, 191, 237, 255];

            if ($selected) {
                $corners = array_map($view->project(...), $entity->frustumCorners($aspect, 2.5));
                $context->beginPath();
                foreach ($corners as $index => $point) {
                    if ($point === null) {
                        continue;
                    }
                    if ($origin !== null) {
                        $context->moveTo(...$origin);
                        $context->lineTo(...$point);
                    }
                    $next = $corners[($index + 1) % 4];
                    if ($next !== null) {
                        $context->moveTo(...$point);
                        $context->lineTo(...$next);
                    }
                }
                $context->strokeWidth(1.5);
                $context->strokeColori(...$color);
                $context->stroke();
            }

            if ($origin !== null) {
                [$x, $y] = $origin;
                $context->beginPath();
                $context->roundedRect($x - 12, $y - 8, 24, 16, 3);
                $context->fillColori(18, 24, 32, 230);
                $context->fill();
                Hud::drawCameraIcon($context, $x, $y, self::CAMERA_ICON_SIZE, $color);
            }
        }
    }

    private function layout(int $width, int $height): void
    {
        $this->toolbar->layout($width, $height);
        $toolbarHeight = $this->toolbar->height();
        $selected = $this->active->selected;
        $this->inspector->layout($width, $height, $toolbarHeight, $selected, $this->collisionLabel($selected));
        $this->sceneSidebar->layout($width, $height, $toolbarHeight, $this->inspector->panelWidth());
        $scene = $this->activeScene();
        $scene->viewportLeftInset = $this->sceneSidebar->viewportInset();
        $scene->viewportRightInset = $this->inspector->viewportInset();
    }

    /** @param array{int, int, int, int} $window */
    private function updateProjections(array $window): void
    {
        [$windowWidth, $windowHeight] = $window;
        $scene = $this->activeScene();
        $left = $scene->viewportLeftInset;
        $top = $this->toolbar->height();
        $width = $scene->viewportWidth($windowWidth);
        $height = $windowHeight - $top;
        $this->views = [];
        if ($height <= 0) {
            return;
        }

        $preview = $this->active->previewCamera;
        if (!$this->fourViews || min($width, $height) < self::VIEW_GAP + 2) {
            $this->focusedView = ViewportKind::Perspective;
            $bounds = new ViewportBounds($left, $top, $width, $height, $window);
            $this->views[ViewportKind::Perspective->value] = ViewportProjection::perspective($scene, $bounds, $preview, $preview === null);
            return;
        }

        $leftWidth = intdiv($width - self::VIEW_GAP, 2);
        $topHeight = intdiv($height - self::VIEW_GAP, 2);
        $right = $left + $leftWidth + self::VIEW_GAP;
        $bottom = $top + $topHeight + self::VIEW_GAP;
        $rightWidth = $width - $leftWidth - self::VIEW_GAP;
        $bottomHeight = $height - $topHeight - self::VIEW_GAP;
        $bounds = new ViewportBounds($left, $top, $leftWidth, $topHeight, $window);
        $this->views[ViewportKind::Perspective->value] = ViewportProjection::perspective($scene, $bounds, $preview, $preview === null);

        foreach ([
            [ViewportKind::Top, $right, $top, $rightWidth, $topHeight],
            [ViewportKind::Front, $left, $bottom, $leftWidth, $bottomHeight],
            [ViewportKind::Right, $right, $bottom, $rightWidth, $bottomHeight],
        ] as [$kind, $x, $y, $w, $h]) {
            $bounds = new ViewportBounds($x, $y, $w, $h, $window);
            $this->views[$kind->value] = ViewportProjection::orthographic(
                $kind,
                $bounds,
                $this->active->viewCenters[$kind->value] ?? new Vec3(0, 0, 0),
                $this->active->viewHalfSizes[$kind->value] ?? self::ORTHOGRAPHIC_HALF_SIZE,
            );
        }
    }

    private function handleShortcut(int $key, int $modifiers): void
    {
        if ($key === GLFW_KEY_F5) {
            $this->play();
        } elseif ($key === GLFW_KEY_S && ($modifiers & (GLFW_MOD_SUPER | GLFW_MOD_CONTROL)) !== 0) {
            $this->projectAction(ProjectAction::Save);
        } elseif ($key === GLFW_KEY_DELETE || (PHP_OS_FAMILY === 'Darwin' && $key === GLFW_KEY_BACKSPACE)) {
            if ($this->sceneRowFocused) {
                $this->confirmDeleteScene($this->active);
            } else {
                $this->deleteSelected();
            }
        } elseif ($key === GLFW_KEY_Z) {
            $shortcut = $modifiers & (GLFW_MOD_SUPER | GLFW_MOD_SHIFT | GLFW_MOD_ALT | GLFW_MOD_CONTROL);
            if ($shortcut === GLFW_MOD_SUPER) {
                $this->undoEdit();
            } elseif ($shortcut === (GLFW_MOD_SUPER | GLFW_MOD_SHIFT)) {
                $this->redoEdit();
            }
        } elseif ($this->drag === null && $this->viewportPress === null) {
            $mode = match ($key) {
                GLFW_KEY_1 => TransformMode::Move,
                GLFW_KEY_E => TransformMode::Rotate,
                GLFW_KEY_R => TransformMode::Scale,
                default => null,
            };
            if ($mode !== null) {
                $this->toolbar->setMode($mode);
            }
        }
    }

    private function deleteSelected(): void
    {
        $entity = $this->active->selected;
        if ($entity === null) {
            return;
        }
        if ($entity->originScene !== null) {
            $this->notice = 'Edit this node in ' . $entity->originScene;
            return;
        }

        $this->finishPointerGesture();
        $scene = $this->activeScene();
        $branch = iterator_to_array($scene->subtree($entity), false);
        if ($branch === []) {
            return;
        }
        $branchIds = array_fill_keys(array_map('spl_object_id', $branch), true);
        $records = [];
        foreach (iterator_to_array($scene->entities(), false) as $index => $node) {
            if (isset($branchIds[spl_object_id($node)])) {
                $records[] = [$node, $index, $node->parent()];
            }
        }
        $camera = $scene->activeCamera();
        $restoreCamera = $camera !== null && isset($branchIds[spl_object_id($camera)]);
        $this->removeEntity($entity);
        $this->recordEdit(new SceneEdit(
            function () use ($scene, $entity, $records, $camera, $restoreCamera): void {
                foreach ($records as [$node]) {
                    if ($node instanceof SceneInstance3D && $node->originScene === null) {
                        $this->checkInstanceSource($node->sourceScene);
                    }
                }
                foreach ($records as [$node, $index]) {
                    $scene->add($node, $index);
                }
                foreach ($records as [$node, , $parent]) {
                    $scene->reparent($node, $parent);
                }
                if ($restoreCamera) {
                    $scene->setActiveCamera($camera);
                }
                $this->selectObject($entity);
            },
            fn () => $this->removeEntity($entity),
        ));
    }

    private function recordEdit(SceneEdit $edit): void
    {
        $this->markDirty();
        $this->active->undoHistory[] = $edit;
        $this->active->redoHistory = [];
    }

    private function undoEdit(): void
    {
        $this->finishPointerGesture();
        $edit = array_pop($this->active->undoHistory);
        if ($edit !== null) {
            try {
                ($edit->undo)();
            } catch (RuntimeException $exception) {
                $this->active->undoHistory[] = $edit;
                $this->notice = $exception->getMessage();
                return;
            }
            $this->markDirty();
            $this->refreshSceneLinks();
            $this->active->redoHistory[] = $edit;
        }
    }

    private function redoEdit(): void
    {
        $this->finishPointerGesture();
        $edit = array_pop($this->active->redoHistory);
        if ($edit !== null) {
            try {
                ($edit->redo)();
            } catch (RuntimeException $exception) {
                $this->active->redoHistory[] = $edit;
                $this->notice = $exception->getMessage();
                return;
            }
            $this->markDirty();
            $this->refreshSceneLinks();
            $this->active->undoHistory[] = $edit;
        }
    }

    private function recordTransform(Entity $entity, TransformSnapshot $before): void
    {
        if ($before->matches($entity)) {
            $before->applyTo($entity);
            return;
        }
        if ($this->activeScene()->contains($entity)) {
            $after = TransformSnapshot::capture($entity);
            $this->recordEdit(new SceneEdit(
                fn () => $this->applyTransform($entity, $before),
                fn () => $this->applyTransform($entity, $after),
            ));
        }
    }

    private function applyTransform(Entity $entity, TransformSnapshot $transform): void
    {
        $transform->applyTo($entity);
        $this->selectObject($entity);
    }

    private function removeEntity(Entity $entity): void
    {
        $scene = $this->activeScene();
        $scene->remove($entity);
        if ($this->active->previewCamera !== null && !$scene->contains($this->active->previewCamera)) {
            $this->active->previewCamera = null;
        }
        if ($this->active->selected !== null && !$scene->contains($this->active->selected)) {
            $this->selectObject(null);
        }
    }

    private function finishPointerGesture(): void
    {
        if ($this->drag !== null) {
            $this->recordTransform($this->drag->entity, $this->drag->initial);
        }

        $this->drag = null;
        $this->viewportPress = null;
        $this->lookCursor = null;
        $this->filePress = null;
        $this->sceneSidebar->cancelNodeDrag();
        $this->sceneSidebar->finishResize();
        $this->inspector->stopDrag();
    }

    private function viewportAt(float $x, float $y): ?ViewportProjection
    {
        if ($this->sceneSidebar->capturesPointer($x, $y) || $this->inspector->capturesPointer($x, $y)) {
            return null;
        }
        foreach ($this->views as $view) {
            if ($view->bounds->contains($x, $y)) {
                return $view;
            }
        }

        return null;
    }

    private function isPreview(ViewportProjection $view): bool
    {
        return $view->kind === ViewportKind::Perspective && $this->active->previewCamera !== null;
    }

    private function navigateViews(Input $input, float $deltaTime): bool
    {
        $hover = $this->toolbar->capturesPointer() ? null : $this->viewportAt($this->cursorX, $this->cursorY);
        $wheel = $hover !== null ? $input->scrollY() : 0.0;
        $perspective = $hover?->kind === ViewportKind::Perspective;
        $moved = $this->active->previewCamera === null && $this->camera->move(
            $this->activeScene(), $input, $deltaTime, $perspective ? $wheel : 0.0,
            keyboard: $this->focusedView === ViewportKind::Perspective,
        );
        if ($moved) {
            $this->markDirty();
        }
        if ($wheel !== 0.0 && $hover !== null && !$perspective) {
            $key = $hover->kind->value;
            $size = $this->active->viewHalfSizes[$key] ?? self::ORTHOGRAPHIC_HALF_SIZE;
            $this->active->viewHalfSizes[$key] = max(0.35, min(80.0, $size * exp(-0.16 * $wheel)));
            return true;
        }

        return $moved;
    }

    /** @param array{int, int, int, int} $window */
    private function updatePointer(float $x, float $y, array $window): void
    {
        $view = $this->views[$this->focusedView->value] ?? null;
        if ($view === null) {
            return;
        }
        if ($this->drag !== null) {
            $this->drag->update($view, $x, $y);
            if ($this->active->previewCamera !== null) {
                $this->updateProjections($window);
            }
        } elseif ($this->updateViewDrag($view, $x, $y)) {
            $this->updateProjections($window);
        }
    }

    private function updateViewDrag(ViewportProjection $view, float $x, float $y): bool
    {
        if ($this->viewportPress === null) {
            return false;
        }

        [$lastX, $lastY] = $this->lookCursor ?? $this->viewportPress;
        $dx = $x - $lastX;
        $dy = $y - $lastY;
        if (($dx === 0.0 && $dy === 0.0) || ($this->lookCursor === null && hypot($dx, $dy) < self::LOOK_DRAG_THRESHOLD)) {
            return false;
        }

        $this->lookCursor = [$x, $y];
        if ($view->kind === ViewportKind::Perspective) {
            $this->camera->look($this->activeScene(), $dx, $dy);
            $this->markDirty();
        } else {
            [$from] = $view->ray($lastX, $lastY);
            [$to] = $view->ray($x, $y);
            $key = $view->kind->value;
            $center = $this->active->viewCenters[$key] ?? new Vec3(0, 0, 0);
            $this->active->viewCenters[$key] = $center + ($from - $to);
        }

        return true;
    }

    private function startGizmoDrag(ViewportProjection $view, float $x, float $y): bool
    {
        $selected = $this->active->selected;
        if ($selected !== null && !$selected instanceof CanvasLayer && $selected->originScene === null) {
            $gizmo = new TransformGizmo($view, $selected, $this->toolbar->mode());
            $handle = $gizmo->handleAt($x, $y);
            if ($handle !== null) {
                $snapPosition = $gizmo->mode === TransformMode::Move ? $this->moveSnap($selected, $handle) : null;
                $this->drag = TransformDrag::begin($selected, $gizmo, $view, $handle, $x, $y, $snapPosition);
                return $this->drag !== null;
            }
        }

        return false;
    }

    /** @return (Closure(Vec3): Vec3)|null */
    private function moveSnap(Entity $node, string $axis): ?Closure
    {
        $gridStep = $this->toolbar->gridSnapStep();
        $objects = $this->toolbar->objectSnapEnabled();
        if ($gridStep === null && !$objects) {
            return null;
        }
        [$snap, $bounds] = PositionSnap::forMove($this->active->scene, $node, $gridStep, $objects);
        return static fn (Vec3 $position): Vec3 => $snap->snap($position, [$axis], $bounds);
    }

    private function pickObject(ViewportProjection $view, float $x, float $y, bool $meshOnly = false): ?Entity
    {
        [$rayOrigin, $rayDirection] = $view->ray($x, $y);
        $selected = null;
        $nearest = INF;
        $camera = null;
        $nearestCamera = self::CAMERA_ICON_SIZE + 3;
        $volume = null;
        $nearestVolume = INF;
        foreach ($this->activeScene()->entities() as $entity) {
            if ($meshOnly && $entity->mesh === null) {
                continue;
            }
            if ($entity instanceof Camera) {
                $point = $view->project($entity->worldPosition());
                if ($point !== null && ($distance = hypot($point[0] - $x, $point[1] - $y)) <= $nearestCamera) {
                    $camera = $entity;
                    $nearestCamera = $distance;
                }
                continue;
            }
            if ($entity instanceof Area3D || ($entity instanceof PhysicsBody3D && $entity->mesh === null)) {
                if ($entity instanceof StaticBody3D && $entity->collisionShape === CollisionShape::Mesh) {
                    $distance = TriangleCollider::forBody($entity)?->raycast($rayOrigin, $rayDirection)?->fraction;
                } else {
                    $bounds = $entity instanceof PhysicsBody3D ? $entity->collisionBounds() : Bounds3D::forNode($entity);
                    $distance = $bounds->rayEntry($rayOrigin, $rayDirection);
                }
                if ($distance !== null && $distance < $nearestVolume) {
                    $volume = $entity;
                    $nearestVolume = $distance;
                }
                continue;
            }
            $mesh = $entity instanceof MeshInstance3D
                ? $entity->meshAtDistance(Vec3::distance($entity->worldPosition(), $view->eye)) : $entity->mesh;
            $distance = $mesh === null ? null : self::hitMesh($entity, $mesh, $rayOrigin, $rayDirection);
            if ($distance !== null && $distance < $nearest) {
                $selected = $entity;
                $nearest = $distance;
            }
        }
        return $camera ?? $selected ?? $volume;
    }

    private static function hitMesh(Entity $entity, Mesh $mesh, Vec3 $rayOrigin, Vec3 $rayDirection): ?float
    {
        // Keep the ray parameter in world space so hits on scaled meshes can be compared.
        $inverse = $entity->inverseModelMatrix();
        if ($inverse === null) {
            return null;
        }
        $origin = $inverse * new Vec4($rayOrigin->x, $rayOrigin->y, $rayOrigin->z, 1.0);
        $direction = $inverse * new Vec4($rayDirection->x, $rayDirection->y, $rayDirection->z, 0.0);
        $localOrigin = new Vec3($origin->x, $origin->y, $origin->z);
        $localDirection = new Vec3($direction->x, $direction->y, $direction->z);
        $bounds = new Bounds3D(new Vec3(...$mesh->minimum), new Vec3(...$mesh->maximum));

        return $bounds->rayEntry($localOrigin, $localDirection) === null
            ? null
            : self::hitTriangles($mesh, $localOrigin, $localDirection);
    }

    private static function hitTriangles(Mesh $mesh, Vec3 $origin, Vec3 $direction): ?float
    {
        $vertices = $mesh->vertices;
        $stride = Mesh::COMPONENTS_PER_VERTEX;
        $nearest = 1.0;
        $hit = null;
        $count = count($vertices);
        for ($i = 0; $i < $count; $i += 3 * $stride) {
            // Möller–Trumbore intersection against both sides of the rendered triangle.
            $a = new Vec3($vertices[$i], $vertices[$i + 1], $vertices[$i + 2]);
            $b = $i + $stride;
            $c = $b + $stride;
            $ab = new Vec3($vertices[$b], $vertices[$b + 1], $vertices[$b + 2]) - $a;
            $ac = new Vec3($vertices[$c], $vertices[$c + 1], $vertices[$c + 2]) - $a;
            $perpendicular = Vec3::cross($direction, $ac);
            $determinant = Vec3::dot($ab, $perpendicular);
            if ($determinant === 0.0) {
                continue;
            }
            $offset = $origin - $a;
            $u = Vec3::dot($offset, $perpendicular) / $determinant;
            if ($u < 0.0 || $u > 1.0) {
                continue;
            }
            $cross = Vec3::cross($offset, $ab);
            $v = Vec3::dot($direction, $cross) / $determinant;
            if ($v < 0.0 || $u + $v > 1.0) {
                continue;
            }
            $distance = Vec3::dot($ac, $cross) / $determinant;
            if ($distance >= 0.0 && $distance <= $nearest) {
                $nearest = $hit = $distance;
            }
        }

        return $hit;
    }

    private function isOccupied(Bounds3D $candidate): bool
    {
        foreach ($this->activeScene()->entities() as $entity) {
            if ($entity->mesh !== null && $candidate->overlaps(Bounds3D::forNode($entity))) {
                return true;
            }
        }

        return false;
    }

    /** @param array{int, int, int, int} $color */
    private function drawCollider(VGContext $context, ViewportProjection $view, Area3D|PhysicsBody3D $node, array $color): void
    {
        if ($node instanceof StaticBody3D && $node->collisionShape === CollisionShape::Mesh && ($mesh = $node->collisionSource()) !== null) {
            $this->drawCollisionTriangles($context, $view, $node, $mesh, $color);
            return;
        }
        $bounds = $node instanceof PhysicsBody3D ? $node->collisionBounds() : Bounds3D::forNode($node);
        $this->drawBounds($context, $view, $bounds, $color);
    }

    private function drawBounds(VGContext $context, ViewportProjection $view, Bounds3D $bounds, array $color): void
    {
        $corners = array_map($view->project(...), $bounds->corners());
        $context->beginPath();
        foreach (Bounds3D::EDGES as [$first, $second]) {
            if ($corners[$first] !== null && $corners[$second] !== null) {
                $context->moveTo(...$corners[$first]);
                $context->lineTo(...$corners[$second]);
            }
        }
        $context->strokeWidth(1.5);
        $context->strokeColori(...$color);
        $context->stroke();
    }

    private function drawPhysicsGuide(VGContext $context, ViewportProjection $view): void
    {
        if ($this->physicsGuide === null) {
            return;
        }
        [$from, $to, $startBox, $endBox, $hit, $normal] = $this->physicsGuide;
        $guide = [120, 207, 255, 255];
        $impact = [255, 205, 117, 255];
        foreach ([[$startBox, $guide], [$endBox, $hit === null ? $guide : $impact]] as [$box, $color]) {
            if ($box !== null) {
                $this->drawBounds($context, $view, $box, $color);
            }
        }
        $segments = [[$from, $to, $guide]];
        if ($hit !== null && $normal !== null) {
            $segments[] = [$hit, $hit + $normal * 0.65, $impact];
        }
        foreach ($segments as [$start, $end, $color]) {
            $a = $view->project($start);
            $b = $view->project($end);
            if ($a === null || $b === null) {
                continue;
            }
            $context->beginPath();
            $context->moveTo(...$a);
            $context->lineTo(...$b);
            $context->strokeWidth(2.0);
            $context->strokeColori(...$color);
            $context->stroke();
        }
        if ($hit !== null && ($point = $view->project($hit)) !== null) {
            $context->beginPath();
            $context->circle($point[0], $point[1], 4.0);
            $context->fillColori(...$impact);
            $context->fill();
        }
    }

    private function drawCollisionTriangles(VGContext $context, ViewportProjection $view, StaticBody3D $node, Mesh $mesh, array $color): void
    {
        $model = $node->modelMatrix();
        $vertices = $mesh->vertices;
        $stride = Mesh::COMPONENTS_PER_VERTEX * 3;
        $count = count($vertices);
        $step = $stride * max(1, (int) ceil($count / ($stride * 1024)));
        $context->beginPath();
        for ($offset = 0; $offset < $count; $offset += $step) {
            $points = [];
            for ($corner = 0; $corner < 3; ++$corner) {
                $i = $offset + $corner * Mesh::COMPONENTS_PER_VERTEX;
                $world = $model * new Vec4($vertices[$i], $vertices[$i + 1], $vertices[$i + 2], 1.0);
                $points[] = $view->project(new Vec3($world->x, $world->y, $world->z));
            }
            if ($points[0] !== null && $points[1] !== null && $points[2] !== null) {
                $context->moveTo(...$points[0]);
                $context->lineTo(...$points[1]);
                $context->lineTo(...$points[2]);
                $context->closePath();
            }
        }
        $context->strokeWidth(1.0);
        $context->strokeColori(...$color);
        $context->stroke();
    }

    private function drawBone(VGContext $context, ViewportProjection $view, Bone3D $bone, bool $selected): void
    {
        $point = $view->project($bone->worldPosition());
        if ($point === null) {
            return;
        }
        $parent = $bone->parent();
        $start = $parent instanceof Bone3D ? $view->project($parent->worldPosition()) : null;
        $color = $selected ? [255, 193, 111, 255] : [104, 190, 255, 255];
        if ($start !== null) {
            $context->beginPath();
            $context->moveTo(...$start);
            $context->lineTo(...$point);
            $context->strokeWidth(2.0);
            $context->strokeColori(...$color);
            $context->stroke();
        }
        $context->beginPath();
        $context->circle($point[0], $point[1], 4.0);
        $context->fillColori(...$color);
        $context->fill();
    }

    private function drawOutline(VGContext $context, ViewportProjection $viewport, Entity $entity): void
    {
        $model = $entity->modelMatrix();
        $points = [];
        foreach ($entity->mesh->boundsCorners() as $corner) {
            $world = $model * $corner;
            $point = $viewport->project(new Vec3($world->x, $world->y, $world->z));
            if ($point === null) {
                return;
            }
            $points[] = $point;
        }

        // Draw the outer boundary of the projected mesh bounds.
        usort($points, static fn (array $a, array $b): int => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]));
        $outline = [];
        foreach ([$points, array_reverse($points)] as $side) {
            $edge = [];
            foreach ($side as $point) {
                while (($count = count($edge)) >= 2) {
                    [$ax, $ay] = $edge[$count - 2];
                    [$bx, $by] = $edge[$count - 1];
                    if (($bx - $ax) * ($point[1] - $ay) > ($by - $ay) * ($point[0] - $ax)) {
                        break;
                    }
                    array_pop($edge);
                }
                $edge[] = $point;
            }
            array_pop($edge);
            array_push($outline, ...$edge);
        }
        if (count($outline) < 2) {
            return;
        }

        $context->beginPath();
        $context->moveTo($outline[0][0], $outline[0][1]);
        foreach (array_slice($outline, 1) as [$x, $y]) {
            $context->lineTo($x, $y);
        }
        $context->closePath();
        $context->strokeWidth(2.0);
        $context->strokeColori(255, 150, 45, 255);
        $context->stroke();
    }
}
