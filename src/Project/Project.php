<?php

declare(strict_types=1);

namespace GameEngine\Project;

use GameEngine\Animation\AnimationPlayer;
use GameEngine\Animation\AnimationTree;
use GameEngine\Audio\AudioBuses;
use GameEngine\Audio\AudioStreamPlayer;
use GameEngine\Audio\AudioStreamPlayer2D;
use GameEngine\Audio\AudioStreamPlayer3D;
use GameEngine\Gameplay\FirstPersonSettings;
use GameEngine\Gameplay\InputMap;
use GameEngine\Gameplay\VisualRule;
use GameEngine\Scene\Area3D;
use GameEngine\Scene\AreaTriggerConnection;
use GameEngine\Scene\Bone3D;
use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\Camera;
use GameEngine\Scene\CameraEffect;
use GameEngine\Scene\CanvasLayer;
use GameEngine\Scene\CollisionObject3D;
use GameEngine\Scene\CollisionShape;
use GameEngine\Scene\Entity;
use GameEngine\Scene\GPUParticles3D;
use GameEngine\Scene\GlobalLighting;
use GameEngine\Scene\Light3D;
use GameEngine\Scene\LightKind;
use GameEngine\Scene\Material3D;
use GameEngine\Scene\Mesh;
use GameEngine\Scene\MeshInstance3D;
use GameEngine\Scene\ParticleStyle;
use GameEngine\Scene\Node3D;
use GameEngine\Scene\RigidBody3D;
use GameEngine\Scene\Scene;
use GameEngine\Scene\SceneComposer;
use GameEngine\Scene\SceneInstance3D;
use GameEngine\Scene\Skeleton3D;
use GameEngine\Scene\Skin3D;
use GameEngine\Scene\SkinnedMesh3D;
use GameEngine\Scene\StaticBody3D;
use GameEngine\Scene\VisualShader;
use GameEngine\UI\Theme;
use GL\Math\Vec3;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/** A project folder containing scenes and an optional PHP game script. */
final class Project
{
    public const PLAYER_DATA_DIRECTORY = '.player-data';

    private const MANIFEST = 'project.json';
    private const VERSION = 2;
    private ?AudioBuses $storedAudioBuses = null;
    private ?InputMap $storedInputMap = null;
    /** @var array<string, ExportOptions>|null */
    private ?array $storedExports = null;

    private function __construct(public readonly string $directory)
    {
    }

    public function name(): string
    {
        return basename($this->directory);
    }

    public function scriptPath(): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . 'game.php';
    }

    /** @internal Updates a PHP file after the user applies an edit in the editor. */
    public static function savePhpFile(string $path, ?string $original, string $source): void
    {
        if ($original !== null && @file_get_contents($path) !== $original) {
            throw new RuntimeException('The file changed on disk. Reopen it to edit the latest version.');
        }
        self::writeFile($path, $source, create: $original === null);
    }

    /**
     * @param list<array{name: string, scene: Scene}> $scenes
     * @param (callable(string): string)|null $mapAsset Relocates asset paths when writing an exported copy.
     * @param (callable(string): string)|null $mapScriptSource Transforms embedded PHP for an exported copy.
     */
    public static function create(
        string $path,
        array $scenes,
        int $startScene,
        ?AudioBuses $audioBuses = null,
        ?InputMap $inputMap = null,
        ?callable $mapAsset = null,
        ?callable $mapScriptSource = null,
    ): self {
        $path = self::expandPath($path);
        if ($path === '' || (!is_dir($path) && !@mkdir($path, 0777, true) && !is_dir($path))) {
            throw new RuntimeException('Could not create project folder.');
        }
        $directory = realpath($path);
        if ($directory === false) {
            throw new RuntimeException('Could not locate project folder.');
        }
        $project = new self($directory);
        $manifest = $project->manifestPath();
        if (file_exists($manifest) || is_link($manifest)) {
            throw new RuntimeException('This folder already contains a project.');
        }

        $script = $project->scriptPath();
        $createdScript = false;
        if (!file_exists($script) && !is_link($script)) {
            $starter = file_get_contents(ProjectRuntime::STARTER_SCRIPT);
            if ($starter === false) {
                throw new RuntimeException('Could not read the starter game script.');
            }
            self::writeFile($script, $starter, create: true);
            $createdScript = true;
        } elseif (!is_file($script)) {
            throw new RuntimeException('The project game script path is already in use.');
        }

        try {
            $project->write($scenes, $startScene, create: true, audioBuses: $audioBuses, inputMap: $inputMap,
                mapAsset: $mapAsset, mapScriptSource: $mapScriptSource);
        } catch (RuntimeException $exception) {
            if ($createdScript && !file_exists($manifest)) {
                @unlink($script);
            }
            throw $exception;
        }

        return $project;
    }

    public static function open(string $path): self
    {
        $resolved = realpath(self::expandPath($path));
        if ($resolved === false) {
            throw new RuntimeException('Project path was not found.');
        }
        $directory = is_dir($resolved) ? $resolved : dirname($resolved);
        $project = new self($directory);
        if ((!is_dir($resolved) && basename($resolved) !== self::MANIFEST) || !is_file($project->manifestPath())) {
            throw new RuntimeException('Choose a folder containing project.json.');
        }

        return $project;
    }

    /** @param list<array{name: string, scene: Scene}> $scenes */
    public function save(
        array $scenes,
        int $startScene,
        ?AudioBuses $audioBuses = null,
        ?InputMap $inputMap = null,
        ?ExportOptions $macExport = null,
        ?array $exports = null,
    ): void {
        $exports ??= $this->exportOptions();
        if ($macExport !== null) {
            $exports[ExportPlatform::MacOS->value] = $macExport;
        }
        $this->write($scenes, $startScene, audioBuses: $audioBuses, inputMap: $inputMap, exports: $exports);
    }

    public function audioBuses(): AudioBuses
    {
        $this->storedAudioBuses ??= self::readAudioBuses($this->readDocument());
        return clone $this->storedAudioBuses;
    }

    public function inputMap(): InputMap
    {
        $this->storedInputMap ??= self::readInputMap($this->readDocument());
        return clone $this->storedInputMap;
    }

    public function macExport(): ExportOptions
    {
        return $this->exportOptions()[ExportPlatform::MacOS->value] ?? new ExportOptions();
    }

    /** @return array<string, ExportOptions> */
    public function exportOptions(): array
    {
        return $this->storedExports ??= $this->readExports($this->readDocument());
    }

    /** @return array<string, ExportOptions> */
    private function readExports(array $document): array
    {
        $exports = [];
        foreach (ExportPlatform::cases() as $platform) {
            $settings = $document[$platform->recordKey()] ?? null;
            if ($settings !== null) {
                $exports[$platform->value] = ExportOptions::fromRecord(
                    self::record($settings, $platform->label() . ' export'), $this->directory, $platform,
                );
            }
        }
        return $exports;
    }

    private static function readAudioBuses(array $document): AudioBuses
    {
        return isset($document['audioBuses']) ? AudioBuses::fromRecord($document['audioBuses']) : new AudioBuses();
    }

    private static function readInputMap(array $document): InputMap
    {
        return isset($document['inputMap']) ? InputMap::fromRecord($document['inputMap']) : new InputMap();
    }

    private function readDocument(): array
    {
        $contents = @file_get_contents($this->manifestPath());
        if ($contents === false) {
            throw new RuntimeException('Could not read project.json.');
        }
        try {
            $document = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid project.json.', previous: $exception);
        }
        unset($contents);
        if (!is_array($document) || !in_array($document['version'] ?? null, [1, self::VERSION], true)) {
            throw new RuntimeException('Unsupported project format.');
        }
        return $document;
    }

    /** @return array{scenes: list<array{name: string, scene: Scene}>, startScene: int, audioBuses: AudioBuses, inputMap: InputMap} */
    public function read(): array
    {
        $document = $this->readDocument();
        $audioBuses = self::readAudioBuses($document);
        $inputMap = self::readInputMap($document);
        $exports = $this->readExports($document);
        $records = self::readList($document['scenes'] ?? null, 'scenes');
        $startScene = $document['startScene'] ?? null;
        if (!is_int($startScene) || !isset($records[$startScene])) {
            throw new RuntimeException('Invalid project start scene.');
        }

        $meshes = [];
        foreach (self::readList($document['meshes'] ?? null, 'meshes') as $mesh) {
            try {
                $vertices = self::readList($mesh['vertices'] ?? $mesh, 'mesh vertices');
                $texcoords = isset($mesh['texcoords']) ? self::readList($mesh['texcoords'], 'mesh UV coordinates') : null;
                $meshes[] = new Mesh($vertices, $texcoords);
            } catch (InvalidArgumentException $exception) {
                throw new RuntimeException('Invalid project mesh.', previous: $exception);
            }
        }
        $materials = [];
        foreach (self::readList($document['materials'] ?? [], 'materials') as $record) {
            if (!is_array($record) || (isset($record['shaderSource']) && !is_string($record['shaderSource']))) {
                throw new RuntimeException('Invalid project material.');
            }
            try {
                $graph = isset($record['visualShader']) ? new VisualShader(self::readList($record['visualShader'], 'visual shader nodes')) : null;
                $materials[] = new Material3D(
                    self::readVector($record['albedo'] ?? null),
                    self::readNumber($record['roughness'] ?? null),
                    self::readNumber($record['metallic'] ?? null),
                    self::readNumber($record['emission'] ?? null),
                    $record['shaderSource'] ?? null,
                    $graph,
                    isset($record['albedoTexture'])
                        ? AssetPath::absolute(self::readName($record['albedoTexture'], 'albedo texture'), $this->directory) : null,
                    isset($record['albedoTextureClamp']) ? self::readBoolean($record['albedoTextureClamp']) : false,
                    self::readList($record['albedoUvTransform'] ?? Material3D::DEFAULT_UV_TRANSFORM, 'albedo UV transform'),
                );
            } catch (InvalidArgumentException $exception) {
                throw new RuntimeException('Invalid project material - ' . $exception->getMessage(), previous: $exception);
            }
        }
        unset($document);

        $scenes = [];
        $names = [];
        foreach ($records as $record) {
            $name = self::readName($record['name'] ?? null, 'scene');
            if (isset($names[$name])) {
                throw new RuntimeException('Project scene names must be unique.');
            }
            $names[$name] = true;
            $scenes[] = ['name' => $name, 'scene' => $this->readScene($record, $meshes, $materials)];
        }

        new SceneComposer($scenes);
        $this->storedAudioBuses = clone $audioBuses;
        $this->storedInputMap = clone $inputMap;
        $this->storedExports = $exports;
        return ['scenes' => $scenes, 'startScene' => $startScene, 'audioBuses' => $audioBuses, 'inputMap' => $inputMap];
    }

    /** @param list<array{name: string, scene: Scene}> $scenes */
    private function write(
        array $scenes,
        int $startScene,
        bool $create = false,
        ?AudioBuses $audioBuses = null,
        ?InputMap $inputMap = null,
        ?callable $mapAsset = null,
        ?callable $mapScriptSource = null,
        array $exports = [],
    ): void {
        if (!isset($scenes[$startScene])) {
            throw new RuntimeException('Choose a valid project start scene.');
        }
        new SceneComposer($scenes);
        $audioBuses ??= $create ? new AudioBuses() : $this->audioBuses();
        $inputMap ??= $create ? new InputMap() : $this->inputMap();
        $mapAsset ??= static fn (string $path): string => $path;
        $meshes = [];
        $meshIndices = [];
        $materials = [];
        $materialIndices = [];
        $records = [];
        foreach ($scenes as ['name' => $name, 'scene' => $scene]) {
            $entities = [];
            $camera = null;
            $nodes = iterator_to_array($scene->authoredEntities(), false);
            $nodeIndices = [];
            foreach ($nodes as $index => $entity) {
                $nodeIndices[spl_object_id($entity)] = $index;
            }
            foreach ($nodes as $entity) {
                $parent = $entity->parent();
                $record = [
                    'name' => $entity->name,
                    'position' => self::components($entity->position),
                    'rotation' => self::components($entity->rotation),
                    'scale' => self::components($entity->scale),
                    'parent' => $parent === null ? null : ($nodeIndices[spl_object_id($parent)]
                        ?? throw new RuntimeException('A local node has a generated parent.')),
                ];
                if ($entity->scriptSource !== null) {
                    $record['scriptSource'] = $mapScriptSource === null ? $entity->scriptSource : $mapScriptSource($entity->scriptSource);
                } elseif ($entity->scriptPath !== null) {
                    $record['script'] = NodeScriptPath::forProject($mapAsset($entity->scriptPath), $this->directory);
                }
                if ($entity instanceof CanvasLayer) {
                    $record['nodeType'] = 'CanvasLayer';
                    $record['canvas'] = $entity->definition();
                }
                if ($entity instanceof StaticBody3D || $entity instanceof RigidBody3D || $entity instanceof Area3D) {
                    $record['nodeType'] = match (true) {
                        $entity instanceof StaticBody3D => 'StaticBody3D',
                        $entity instanceof RigidBody3D => 'RigidBody3D',
                        default => 'Area3D',
                    };
                }
                if ($entity instanceof CollisionObject3D) {
                    $record['collision'] = ['layer' => $entity->collisionLayer, 'mask' => $entity->collisionMask];
                }
                if ($entity instanceof Area3D && $entity->triggerConnections() !== []) {
                    $record['triggerConnections'] = array_map(
                        static fn (AreaTriggerConnection $connection): array => $connection->record(), $entity->triggerConnections(),
                    );
                }
                if ($entity instanceof StaticBody3D) {
                    if ($entity->collisionShape !== CollisionShape::Box) {
                        $record['collision']['shape'] = $entity->collisionShape->value;
                    }
                    if ($entity->collisionMesh !== null) {
                        $record['collision']['mesh'] = self::meshIndex($entity->collisionMesh, $meshes, $meshIndices);
                    }
                }
                if ($entity instanceof MeshInstance3D) {
                    $record['nodeType'] = 'MeshInstance3D';
                    $record['visibilityRange'] = [$entity->visibilityRangeBegin, $entity->visibilityRangeEnd];
                    foreach ($entity->lods() as [$distance, $lod]) {
                        $record['lods'][] = [$distance, self::meshIndex($lod, $meshes, $meshIndices)];
                    }
                }
                if ($entity instanceof Light3D) {
                    $record['nodeType'] = $entity->kind->value;
                    $record['light'] = [
                        'color' => [$entity->red, $entity->green, $entity->blue], 'energy' => $entity->energy,
                        'range' => $entity->range, 'spotAngle' => $entity->spotAngle,
                    ];
                    if ($entity->limitToLightingVolume) {
                        $record['light']['limitToLightingVolume'] = true;
                    }
                }
                if ($entity instanceof AudioStreamPlayer) {
                    $record['nodeType'] = match (true) {
                        $entity instanceof AudioStreamPlayer2D => 'AudioStreamPlayer2D',
                        $entity instanceof AudioStreamPlayer3D => 'AudioStreamPlayer3D',
                        default => 'AudioStreamPlayer',
                    };
                    $record['audio'] = $this->audioRecord($entity, $mapAsset);
                }
                if ($entity instanceof SceneInstance3D) {
                    $record['nodeType'] = 'SceneInstance3D';
                    $record['sceneSource'] = $entity->sourceScene;
                }
                if ($entity instanceof GPUParticles3D) {
                    $record['nodeType'] = 'GPUParticles3D';
                    $record['particles'] = [
                        'amount' => $entity->amount, 'lifetime' => $entity->lifetime, 'speed' => $entity->speed,
                        'pointSize' => $entity->pointSize, 'color' => $entity->color,
                        'style' => $entity->style->value,
                    ];
                }
                if ($entity instanceof AnimationPlayer || $entity instanceof AnimationTree) {
                    $record['nodeType'] = $entity instanceof AnimationPlayer ? 'AnimationPlayer' : 'AnimationTree';
                    $record['animation'] = $entity->definition();
                } elseif ($entity instanceof Bone3D) {
                    $record['nodeType'] = 'Bone3D';
                    $record['rest'] = $entity->rest();
                } elseif ($entity instanceof Skeleton3D) {
                    $record['nodeType'] = 'Skeleton3D';
                } elseif ($entity instanceof SkinnedMesh3D) {
                    $record['nodeType'] = 'SkinnedMesh3D';
                    $record['skin'] = [
                        'skeleton' => $entity->skeletonPath, 'joints' => $entity->skin->joints, 'weights' => $entity->skin->weights,
                    ];
                    if ($entity->skin->inverseBinds !== null) {
                        $record['skin']['inverseBinds'] = $entity->skin->inverseBinds;
                    }
                }
                if ($entity->groups() !== []) {
                    $record['groups'] = $entity->groups();
                }
                if ($entity->visualRules() !== []) {
                    $record['visualRules'] = array_map(static fn (VisualRule $rule): array => $rule->record(), $entity->visualRules());
                }
                if ($entity->material !== null) {
                    $material = $entity->material;
                    $key = spl_object_id($material);
                    if (!isset($materialIndices[$key])) {
                        $materialIndices[$key] = count($materials);
                        $materialRecord = [
                            'albedo' => $material->albedo, 'roughness' => $material->roughness,
                            'metallic' => $material->metallic, 'emission' => $material->emission,
                            'shaderSource' => $material->shaderSource, 'visualShader' => $material->visualShader?->nodes,
                        ];
                        if ($material->albedoTexturePath !== null) {
                            $materialRecord['albedoTexture'] = AssetPath::forProject(
                                AssetPath::absolute($mapAsset($material->albedoTexturePath), $this->directory), $this->directory,
                            );
                            if ($material->albedoTextureClamp) {
                                $materialRecord['albedoTextureClamp'] = true;
                            }
                            if ($material->albedoUvTransform !== Material3D::DEFAULT_UV_TRANSFORM) {
                                $materialRecord['albedoUvTransform'] = $material->albedoUvTransform;
                            }
                        }
                        $materials[] = $materialRecord;
                    }
                    $record['material'] = $materialIndices[$key];
                }
                if ($entity instanceof RigidBody3D) {
                    $record['physics'] = [
                        'mass' => $entity->mass,
                        'gravityScale' => $entity->gravityScale,
                        'bounce' => $entity->bounce,
                        'linearVelocity' => self::components($entity->linearVelocity),
                    ];
                }
                if ($entity instanceof Camera) {
                    $record['fieldOfView'] = $entity->fieldOfView;
                    if ($entity->viewEffect !== CameraEffect::Normal) {
                        $record['viewEffect'] = $entity->viewEffect->value;
                    }
                    if ($entity === $scene->activeCamera()) {
                        $camera = count($entities);
                    }
                } elseif ($entity instanceof Node3D) {
                    $record['nodeType'] = 'Node3D';
                } elseif ($entity->mesh !== null) {
                    $record['mesh'] = self::meshIndex($entity->mesh, $meshes, $meshIndices);
                }
                $entities[] = $record;
            }
            $lighting = $scene->lighting === null ? null : get_object_vars($scene->lighting);
            if (isset($lighting['skyImagePath'])) {
                $lighting['skyImagePath'] = AssetPath::forProject(
                    AssetPath::absolute($mapAsset($lighting['skyImagePath']), $this->directory), $this->directory,
                );
            }
            if (($blend = $scene->lighting?->skyBlend()) !== null) {
                $lighting['skyBlend'] = [
                    AssetPath::forProject(AssetPath::absolute($mapAsset($blend[0]), $this->directory), $this->directory), $blend[1],
                ];
            }
            if (($volume = $scene->lighting?->lightingVolume()) !== null) {
                $lighting['volume'] = [self::components($volume[0]->minimum), self::components($volume[0]->maximum), $volume[1]];
            }
            $records[] = [
                'name' => $name,
                'cameraPosition' => self::components($scene->cameraPosition),
                'cameraTarget' => self::components($scene->cameraTarget),
                'gravity' => self::components($scene->gravity),
                'showGrid' => $scene->showGrid,
                'lighting' => $lighting,
                'activeCamera' => $camera,
                'baseScene' => $scene->baseScene,
                'entities' => $entities,
            ];
            $sceneIndex = count($records) - 1;
            if ($scene->firstPerson !== null) {
                $records[$sceneIndex]['firstPerson'] = $scene->firstPerson->record();
            }
            if ($scene->overlayTheme !== null) {
                $records[$sceneIndex]['overlayTheme'] = $scene->overlayTheme->definition();
            }
        }

        $document = ['version' => self::VERSION, 'startScene' => $startScene, 'scenes' => $records, 'meshes' => $meshes,
            'materials' => $materials, 'audioBuses' => $audioBuses->definition(), 'inputMap' => $inputMap->definition()];
        foreach (ExportPlatform::cases() as $platform) {
            $exportRecord = ($exports[$platform->value] ?? null)?->definition($this->directory) ?? [];
            if ($exportRecord !== []) {
                $document[$platform->recordKey()] = $exportRecord;
            }
        }
        try {
            $json = json_encode(
                $document,
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $exception) {
            throw new RuntimeException('Could not encode the project.', previous: $exception);
        }
        $json .= "\n";
        self::writeFile($this->manifestPath(), $json, $create);
        $this->storedAudioBuses = clone $audioBuses;
        $this->storedInputMap = clone $inputMap;
        $this->storedExports = $exports;
    }

    private function audioRecord(AudioStreamPlayer $player, callable $mapAsset): array
    {
        $path = $player->streamPath;
        $record = [
            'stream' => $path === null ? null : AssetPath::forProject(AssetPath::absolute($mapAsset($path), $this->directory), $this->directory),
            'bus' => $player->bus, 'volumeDb' => $player->volumeDb, 'pitchScale' => $player->pitchScale,
            'autoplay' => $player->autoplay, 'loop' => $player->loop,
        ];
        if ($player instanceof AudioStreamPlayer2D || $player instanceof AudioStreamPlayer3D) {
            $record['maxDistance'] = $player->maxDistance;
        }
        if ($player instanceof AudioStreamPlayer3D) {
            $record['unitSize'] = $player->unitSize;
        }
        return $record;
    }

    private static function meshIndex(Mesh $mesh, array &$meshes, array &$indices): int
    {
        $key = spl_object_id($mesh);
        if (!isset($indices[$key])) {
            $indices[$key] = count($meshes);
            $meshes[] = $mesh->texcoords === null ? $mesh->vertices
                : ['vertices' => $mesh->vertices, 'texcoords' => $mesh->texcoords];
        }
        return $indices[$key];
    }

    /** @param array<string, mixed> $record @param list<Mesh> $meshes @param list<Material3D> $materials */
    private function readScene(array $record, array $meshes, array $materials): Scene
    {
        $scene = new Scene();
        $scene->cameraPosition = new Vec3(...self::readVector($record['cameraPosition'] ?? null));
        $scene->cameraTarget = new Vec3(...self::readVector($record['cameraTarget'] ?? null));
        if (isset($record['gravity'])) {
            $scene->gravity = new Vec3(...self::readVector($record['gravity']));
        }
        $scene->showGrid = self::readBoolean($record['showGrid'] ?? null);
        $scene->lighting = $this->readLighting($record['lighting'] ?? null);
        try {
            if (isset($record['firstPerson'])) {
                $scene->firstPerson = FirstPersonSettings::fromRecord(self::record($record['firstPerson'], 'player controls'));
            }
            if (isset($record['overlayTheme'])) {
                $scene->overlayTheme = Theme::fromRecord(self::record($record['overlayTheme'], 'overlay theme'));
            }
        } catch (InvalidArgumentException $error) {
            throw new RuntimeException('Invalid scene settings - ' . $error->getMessage(), previous: $error);
        }
        if (isset($record['baseScene'])) {
            $scene->baseScene = self::readName($record['baseScene'], 'base scene');
        }
        $entities = [];
        $records = self::readList($record['entities'] ?? null, 'entities');
        foreach ($records as $data) {
            $name = self::readName($data['name'] ?? null, 'object');
            if (array_key_exists('fieldOfView', $data)) {
                try {
                    $entity = new Camera($name, self::readNumber($data['fieldOfView']));
                } catch (InvalidArgumentException $exception) {
                    throw new RuntimeException('Invalid project camera.', previous: $exception);
                }
                if (array_key_exists('viewEffect', $data)) {
                    $effect = $data['viewEffect'];
                    $effect = is_string($effect) ? CameraEffect::tryFrom($effect) : null;
                    $entity->viewEffect = $effect ?? throw new RuntimeException('Invalid camera view effect.');
                }
            } else {
                $index = $data['mesh'] ?? null;
                if ($index !== null && (!is_int($index) || !isset($meshes[$index]))) {
                    throw new RuntimeException('Invalid object mesh reference.');
                }
                $mesh = $index === null ? null : $meshes[$index];
                try {
                    $entity = match ($data['nodeType'] ?? null) {
                        'Node3D' => new Node3D($name),
                        'CanvasLayer' => new CanvasLayer($name),
                        'StaticBody3D' => self::readStaticBody($mesh, $name, $data['collision'] ?? [], $meshes),
                        'RigidBody3D' => new RigidBody3D($mesh, $name),
                        'Area3D' => new Area3D($name),
                        'SceneInstance3D' => new SceneInstance3D(self::readName($data['sceneSource'] ?? null, 'scene source'), $name),
                        'GPUParticles3D' => new GPUParticles3D($name),
                        'AnimationPlayer' => new AnimationPlayer($name),
                        'AnimationTree' => new AnimationTree($name),
                        'AudioStreamPlayer' => new AudioStreamPlayer($name),
                        'AudioStreamPlayer2D' => new AudioStreamPlayer2D($name),
                        'AudioStreamPlayer3D' => new AudioStreamPlayer3D($name),
                        'Skeleton3D' => new Skeleton3D($name),
                        'Bone3D' => new Bone3D($name, self::record($data['rest'] ?? null, 'bone rest pose')),
                        'SkinnedMesh3D' => self::readSkinnedMesh($mesh, $data['skin'] ?? null, $name),
                        'MeshInstance3D' => new MeshInstance3D($mesh ?? throw new RuntimeException('A mesh instance needs a mesh.'), $name),
                        'DirectionalLight3D', 'OmniLight3D', 'SpotLight3D' => self::readLight(LightKind::from($data['nodeType']), $data['light'] ?? [], $name),
                        default => $mesh === null ? new Entity(null, $name) : new MeshInstance3D($mesh, $name),
                    };
                    if ($entity instanceof AnimationPlayer || $entity instanceof AnimationTree) {
                        $entity->configure(self::record($data['animation'] ?? null, 'animation'));
                    } elseif ($entity instanceof CanvasLayer) {
                        $entity->configure(self::record($data['canvas'] ?? [], 'canvas layer'));
                    }
                } catch (InvalidArgumentException $exception) {
                    throw new RuntimeException('Invalid data for ' . $name . ' - ' . $exception->getMessage(), previous: $exception);
                }
            }
            if ($entity instanceof MeshInstance3D) {
                self::readMeshVisibility($entity, $data, $meshes);
            }
            if ($entity instanceof AudioStreamPlayer) {
                $this->readAudioPlayer($entity, self::record($data['audio'] ?? [], 'audio player'));
            }
            if ($entity instanceof CollisionObject3D && isset($data['collision'])) {
                $collision = self::record($data['collision'], 'collision');
                $entity->collisionLayer = self::readCollisionBits($collision['layer'] ?? 1);
                $entity->collisionMask = self::readCollisionBits($collision['mask'] ?? 1);
            }
            if ($entity instanceof Area3D && isset($data['triggerConnections'])) {
                try {
                    $entity->setTriggerConnections(array_map(
                        AreaTriggerConnection::fromRecord(...), self::readList($data['triggerConnections'], 'Area3D trigger connections'),
                    ));
                } catch (InvalidArgumentException $exception) {
                    throw new RuntimeException('Invalid trigger on ' . $name . ' - ' . $exception->getMessage(), previous: $exception);
                }
            }
            if ($entity instanceof RigidBody3D) {
                $physics = $data['physics'] ?? [];
                if (!is_array($physics)) {
                    throw new RuntimeException('Invalid rigid body properties.');
                }
                $entity->mass = self::readNumber($physics['mass'] ?? 1.0);
                $entity->gravityScale = self::readNumber($physics['gravityScale'] ?? 1.0);
                $entity->bounce = self::readNumber($physics['bounce'] ?? 0.0);
                $entity->linearVelocity = new Vec3(...self::readVector($physics['linearVelocity'] ?? [0.0, 0.0, 0.0]));
            }
            if ($entity instanceof GPUParticles3D) {
                $particles = $data['particles'] ?? [];
                if (!is_array($particles) || !is_int($particles['amount'] ?? $entity->amount)) {
                    throw new RuntimeException('Invalid GPU particle properties.');
                }
                $entity->amount = $particles['amount'] ?? $entity->amount;
                $entity->lifetime = self::readNumber($particles['lifetime'] ?? $entity->lifetime);
                $entity->speed = self::readNumber($particles['speed'] ?? $entity->speed);
                $entity->pointSize = self::readNumber($particles['pointSize'] ?? $entity->pointSize);
                $entity->color = self::readVector($particles['color'] ?? $entity->color);
                $style = $particles['style'] ?? ParticleStyle::Point->value;
                $entity->style = (is_string($style) ? ParticleStyle::tryFrom($style) : null)
                    ?? throw new RuntimeException('Invalid GPU particle style.');
            }
            $entity->position = new Vec3(...self::readVector($data['position'] ?? null));
            $entity->rotation = new Vec3(...self::readVector($data['rotation'] ?? null));
            $entity->scale = new Vec3(...self::readVector($data['scale'] ?? null));
            if (isset($data['material'])) {
                $index = $data['material'];
                if (!is_int($index) || !isset($materials[$index])) {
                    throw new RuntimeException('Invalid object material reference.');
                }
                $entity->material = $materials[$index];
            }
            foreach (self::readList($data['groups'] ?? [], 'groups') as $group) {
                $entity->addToGroup(self::readName($group, 'group'));
            }
            if (isset($data['visualRules'])) {
                try {
                    $entity->setVisualRules(array_map(VisualRule::fromRecord(...), self::readList($data['visualRules'], 'visual events')));
                } catch (InvalidArgumentException $error) {
                    throw new RuntimeException('Invalid visual event on ' . $name . ' - ' . $error->getMessage(), previous: $error);
                }
            }
            if (isset($data['scriptSource'])) {
                if (!is_string($data['scriptSource'])) {
                    throw new RuntimeException('Invalid PHP source for ' . $name . '.');
                }
                $entity->scriptSource = $data['scriptSource'];
            } elseif (isset($data['script'])) {
                if (!is_string($data['script'])) {
                    throw new RuntimeException('Invalid script path for ' . $name . '.');
                }
                $entity->scriptPath = NodeScriptPath::absolute($data['script'], $this->directory);
            }
            $scene->add($entity);
            $entities[] = $entity;
        }
        foreach ($records as $index => $data) {
            $parent = $data['parent'] ?? null;
            if ($parent === null) {
                continue;
            }
            if (!is_int($parent) || !isset($entities[$parent])) {
                throw new RuntimeException('Invalid project parent reference.');
            }
            try {
                $scene->reparent($entities[$index], $entities[$parent]);
            } catch (InvalidArgumentException $exception) {
                throw new RuntimeException('Invalid project scene tree.', previous: $exception);
            }
        }
        $camera = $record['activeCamera'] ?? null;
        if ($camera !== null) {
            if (!is_int($camera) || !(($entities[$camera] ?? null) instanceof Camera)) {
                throw new RuntimeException('Invalid scene camera reference.');
            }
            $scene->setActiveCamera($entities[$camera]);
        }

        return $scene;
    }

    /** @param list<Mesh> $meshes */
    private static function readStaticBody(?Mesh $mesh, string $name, mixed $record, array $meshes): StaticBody3D
    {
        $data = self::record($record, 'collision');
        $index = $data['mesh'] ?? null;
        if ($index !== null && (!is_int($index) || !isset($meshes[$index]))) {
            throw new RuntimeException('Invalid collision mesh reference.');
        }
        $value = $data['shape'] ?? CollisionShape::Box->value;
        $shape = is_string($value) ? CollisionShape::tryFrom($value) : null;
        if ($shape === null) {
            throw new RuntimeException('Invalid static collision shape.');
        }
        return new StaticBody3D($mesh, $name, $index === null ? null : $meshes[$index], $shape);
    }

    private static function readSkinnedMesh(?Mesh $mesh, mixed $record, string $name): SkinnedMesh3D
    {
        $data = self::record($record, 'skin');
        if ($mesh === null) {
            throw new RuntimeException('A skinned node needs a mesh.');
        }
        $skin = new Skin3D($mesh, self::readList($data['joints'] ?? null, 'skin joints'),
            self::readList($data['weights'] ?? null, 'skin weights'),
            isset($data['inverseBinds']) ? self::readList($data['inverseBinds'], 'skin inverse binds') : null);
        return new SkinnedMesh3D($skin, self::readName($data['skeleton'] ?? null, 'skeleton path'), $name);
    }

    private function readAudioPlayer(AudioStreamPlayer $player, array $record): void
    {
        $path = $record['stream'] ?? null;
        if ($path !== null) {
            $player->streamPath = AssetPath::absolute(self::readName($path, 'audio stream'), $this->directory);
        }
        $player->bus = self::readName($record['bus'] ?? AudioBuses::MASTER, 'audio bus');
        $player->volumeDb = self::readNumber($record['volumeDb'] ?? $player->volumeDb);
        $player->pitchScale = self::readNumber($record['pitchScale'] ?? $player->pitchScale);
        $player->autoplay = self::readBoolean($record['autoplay'] ?? false);
        $player->loop = self::readBoolean($record['loop'] ?? false);
        if ($player instanceof AudioStreamPlayer2D || $player instanceof AudioStreamPlayer3D) {
            $player->maxDistance = self::readNumber($record['maxDistance'] ?? $player->maxDistance);
        }
        if ($player instanceof AudioStreamPlayer3D) {
            $player->unitSize = self::readNumber($record['unitSize'] ?? $player->unitSize);
        }
    }

    private static function readLight(LightKind $kind, mixed $record, string $name): Light3D
    {
        $data = self::record($record, 'light');
        $light = new Light3D($kind, $name);
        [$light->red, $light->green, $light->blue] = self::readVector($data['color'] ?? [1.0, 1.0, 1.0]);
        $light->energy = self::readNumber($data['energy'] ?? $light->energy);
        $light->range = self::readNumber($data['range'] ?? $light->range);
        $light->limitToLightingVolume = self::readBoolean($data['limitToLightingVolume'] ?? false);
        $light->spotAngle = self::readNumber($data['spotAngle'] ?? $light->spotAngle);
        if (min($light->red, $light->green, $light->blue, $light->energy) < 0.0 || max($light->red, $light->green, $light->blue) > 1.0
            || $light->range <= 0.0 || $light->spotAngle <= 0.0 || $light->spotAngle >= 90.0) {
            throw new RuntimeException('Invalid settings for ' . $name . '.');
        }
        return $light;
    }

    /** @param list<Mesh> $meshes */
    private static function readMeshVisibility(MeshInstance3D $entity, array $data, array $meshes): void
    {
        $range = self::readList($data['visibilityRange'] ?? [0.0, 0.0], 'visibility range');
        if (count($range) !== 2) {
            throw new RuntimeException('A visibility range needs a start and end distance.');
        }
        [$begin, $end] = array_map(self::readNumber(...), $range);
        if ($begin < 0.0 || $end < 0.0) {
            throw new RuntimeException('Visibility distances must be nonnegative.');
        }
        $entity->visibilityRangeBegin = $begin;
        $entity->visibilityRangeEnd = $end;
        foreach (self::readList($data['lods'] ?? [], 'LODs') as $entry) {
            $lod = self::readList($entry, 'LOD');
            if (count($lod) !== 2 || !is_int($lod[1]) || !isset($meshes[$lod[1]]) || self::readNumber($lod[0]) <= 0.0) {
                throw new RuntimeException('An LOD needs a positive distance and a mesh reference.');
            }
            $entity->addLod((float) $lod[0], $meshes[$lod[1]]);
        }
    }

    private static function record(mixed $value, string $name): array
    {
        if (!is_array($value)) {
            throw new RuntimeException('Invalid project ' . $name . '.');
        }
        return $value;
    }

    private function readLighting(mixed $record): ?GlobalLighting
    {
        if ($record === null) {
            return null;
        }
        if (!is_array($record)) {
            throw new RuntimeException('Invalid scene lighting.');
        }

        $lighting = new GlobalLighting();
        foreach (get_object_vars($lighting) as $property => $default) {
            $value = $record[$property] ?? $default;
            $lighting->{$property} = match (true) {
                $property === 'skyImagePath' => $value === null ? null
                    : AssetPath::absolute(self::readName($value, 'sky image'), $this->directory),
                is_bool($default) => self::readBoolean($value),
                is_array($default) => self::readVector($value),
                default => self::readNumber($value),
            };
        }
        if (isset($record['skyBlend'])) {
            $blend = self::readList($record['skyBlend'], 'sky blend');
            if (count($blend) !== 2) {
                throw new RuntimeException('The sky blend needs an image and weight.');
            }
            $lighting->setSkyBlend(AssetPath::absolute(self::readName($blend[0], 'sky image'), $this->directory), self::readNumber($blend[1]));
        }
        if (isset($record['volume'])) {
            $volume = self::readList($record['volume'], 'lighting volume');
            if (count($volume) !== 3) {
                throw new RuntimeException('The lighting volume needs bounds and brightness.');
            }
            $bounds = new Bounds3D(new Vec3(...self::readVector($volume[0])), new Vec3(...self::readVector($volume[1])));
            if (!$bounds->hasVolume()) {
                throw new RuntimeException('The lighting volume needs positive dimensions.');
            }
            $lighting->setLightingVolume($bounds, self::readNumber($volume[2]));
        }

        return $lighting;
    }

    /** @return list<mixed> */
    private static function readList(mixed $values, string $name): array
    {
        if (!is_array($values) || !array_is_list($values)) {
            throw new RuntimeException("Invalid project $name.");
        }
        return $values;
    }

    private static function readName(mixed $value, string $type): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException("Invalid project $type name.");
        }
        return $value;
    }

    /** @return array{float, float, float} */
    private static function readVector(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values) || count($values) !== 3) {
            throw new RuntimeException('Invalid project vector.');
        }
        return [self::readNumber($values[0]), self::readNumber($values[1]), self::readNumber($values[2])];
    }

    private static function readNumber(mixed $value): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite($value)) {
            throw new RuntimeException('Invalid project number.');
        }
        return (float) $value;
    }

    private static function readCollisionBits(mixed $value): int
    {
        if (!is_int($value) || $value < 0 || $value > CollisionObject3D::ALL_LAYERS) {
            throw new RuntimeException('Invalid project collision layer or mask.');
        }
        return $value;
    }

    private static function readBoolean(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new RuntimeException('Invalid project boolean.');
        }
        return $value;
    }

    /** @return array{float, float, float} */
    private static function components(Vec3 $vector): array
    {
        return [$vector->x, $vector->y, $vector->z];
    }

    private function manifestPath(): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . self::MANIFEST;
    }

    private static function expandPath(string $path): string
    {
        $home = getenv('HOME') ?: getenv('USERPROFILE');
        if ($home !== false && (str_starts_with($path, '~/') || str_starts_with($path, '~\\'))) {
            $path = $home . substr($path, 1);
        }
        if (str_contains($path, "\0")) {
            throw new RuntimeException('Invalid project path.');
        }
        return $path;
    }

    private static function writeFile(string $path, string $contents, bool $create): void
    {
        $directory = dirname($path);
        $temporary = @tempnam($directory, '.project-');
        if ($temporary === false) {
            throw new RuntimeException('Could not write to the project folder.');
        }
        try {
            if (dirname($temporary) !== $directory || @file_put_contents($temporary, $contents) !== strlen($contents)) {
                throw new RuntimeException('Could not write the project file.');
            }
            $permissions = $create ? false : @fileperms($path);
            if ($permissions !== false) {
                @chmod($temporary, $permissions & 0777);
            }
            $installed = $create ? @link($temporary, $path) : @rename($temporary, $path);
            if (!$installed) {
                throw new RuntimeException($create && (file_exists($path) || is_link($path))
                    ? 'A project file already exists at that path.'
                    : 'Could not save the project file.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
