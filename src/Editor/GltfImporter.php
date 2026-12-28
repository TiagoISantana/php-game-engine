<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Animation\AnimationPlayer;
use GameEngine\Animation\AnimationTree;
use GameEngine\Scene\Bone3D;
use GameEngine\Scene\Bounds3D;
use GameEngine\Scene\Entity;
use GameEngine\Scene\Material3D;
use GameEngine\Scene\Mesh;
use GameEngine\Scene\MeshInstance3D;
use GameEngine\Scene\Node3D;
use GameEngine\Scene\Scene;
use GameEngine\Scene\Skeleton3D;
use GameEngine\Scene\Skin3D;
use GameEngine\Scene\SkinnedMesh3D;
use Generator;
use GL\Math\Mat4;
use GL\Math\Quat;
use GL\Math\Vec3;
use GL\Math\Vec4;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/** @internal Imports glTF 2.0 geometry, skins and animation branches. */
final class GltfImporter
{
    /** @var array<int, ?string> */
    private array $imagePaths = [];

    /**
     * @param list<string> $buffers
     * @param (Closure(?string, ?string): ?string)|null $resolveImage Receives an image URI and embedded bytes when available.
     * @param array<string, Material3D> $fallbackMaterials
     */
    private function __construct(
        private readonly array $document,
        private readonly array $buffers,
        private readonly ?Closure $resolveImage,
        private readonly array $fallbackMaterials,
        private readonly ?Mat4 $rootTransform,
    ) {
    }

    /** @return list<MeshInstance3D> */
    public static function load(string $path, ?Closure $resolveImage = null, array $fallbackMaterials = [], ?Mat4 $rootTransform = null): array
    {
        return self::read($path, $resolveImage, $fallbackMaterials, $rootTransform)->instances();
    }

    /** @return array{nodes: list<array{Entity, ?Entity}>, bounds: ?Bounds3D} */
    public static function loadBranch(
        string $path,
        Node3D $root,
        ?Closure $resolveImage = null,
        array $fallbackMaterials = [],
        ?Mat4 $rootTransform = null,
        bool $includeRig = true,
    ): array {
        return self::read($path, $resolveImage, $fallbackMaterials, $rootTransform)->branch($root, $includeRig);
    }

    private static function read(string $path, ?Closure $resolveImage, array $fallbackMaterials, ?Mat4 $rootTransform): self
    {
        $source = realpath($path);
        if ($source === false || !is_file($source) || ($file = @file_get_contents($source)) === false) {
            throw new RuntimeException('Could not open glTF file.');
        }
        [$json, $binary] = str_starts_with($file, 'glTF') ? self::binaryChunks($file) : [$file, null];
        try {
            $document = json_decode($json, true, 128, JSON_THROW_ON_ERROR);
            if (($document['asset']['version'] ?? null) !== '2.0') {
                throw new RuntimeException('Choose a glTF 2.0 asset.');
            }
            if (($document['extensionsRequired'] ?? []) !== []) {
                throw new RuntimeException('This glTF requires unsupported extensions.');
            }
            $buffers = self::loadBuffers($document['buffers'] ?? [], dirname($source), $binary);
            return new self($document, $buffers, $resolveImage, $fallbackMaterials, $rootTransform);
        } catch (JsonException | InvalidArgumentException $error) {
            throw new RuntimeException('Invalid glTF model - ' . $error->getMessage(), previous: $error);
        }
    }

    /** @return array{nodes: list<array{Entity, ?Entity}>, bounds: ?Bounds3D} */
    private function branch(Node3D $root, bool $includeRig): array
    {
        $skins = $includeRig ? self::records($this->document['skins'] ?? [], 'skins') : [];
        $animations = $includeRig ? self::records($this->document['animations'] ?? [], 'animations') : [];
        $definitions = $includeRig ? self::records($this->document['nodes'] ?? [], 'nodes') : [];
        $jointNodes = [];
        foreach ($skins as $skin) {
            foreach (self::indices($skin['joints'] ?? null, 'skin joints') as $joint) {
                $jointNodes[$joint] = true;
            }
        }
        // Blender exports bone tags even when the armature has no attached mesh.
        foreach ($definitions as $index => $definition) {
            if (in_array($definition['extras']['phpGameEngineBone'] ?? false, [true, 1], true)) {
                $jointNodes[$index] = true;
            }
        }
        if ($jointNodes === [] && $skins === [] && $animations === []) {
            $meshes = $this->instances();
            return [
                'nodes' => [[$root, null], ...array_map(static fn (Entity $mesh): array => [$mesh, $root], $meshes)],
                'bounds' => Bounds3D::enclosing(array_map(Bounds3D::forNode(...), $meshes)),
            ];
        }

        $scene = new Scene();
        $scene->add($root);
        try {
            return $this->riggedBranch($root, $scene, $definitions, $jointNodes, $skins, $animations);
        } finally {
            $scene->remove($root);
        }
    }

    /** @return array{nodes: list<array{Entity, ?Entity}>, bounds: ?Bounds3D} */
    private function riggedBranch(Node3D $root, Scene $scene, array $definitions, array $jointNodes, array $skins, array $animations): array
    {
        $meshes = self::records($this->document['meshes'] ?? [], 'meshes');
        $branch = [[$root, null]];
        $skeleton = $jointNodes === [] && $skins === [] ? null : new Skeleton3D();
        $container = $skeleton ?? ($this->rootTransform === null ? $root : new Node3D('Model'));
        if ($container !== $root) {
            if ($this->rootTransform !== null) {
                self::applyMatrix($container, $this->rootTransform);
            }
            self::appendNode($scene, $branch, $container, $root);
        }

        $nodes = [];
        $names = [spl_object_id($root) => ['AnimationPlayer' => true, 'AnimationTree' => true]];
        foreach ($this->hierarchy($definitions) as [$index, $definition, $parentIndex]) {
            $parent = $parentIndex === null ? $container : $nodes[$parentIndex];
            $label = $definition['name'] ?? '';
            $name = self::uniqueName(is_string($label) ? $label : '', $parent, $names);
            $node = isset($jointNodes[$index]) ? new Bone3D($name) : new Node3D($name);
            self::applyNodeTransform($node, $definition);
            if ($node instanceof Bone3D) {
                $node->setRest($node->pose());
            }
            self::appendNode($scene, $branch, $node, $parent);
            $nodes[$index] = $node;
        }

        $boxes = $bindings = [];
        foreach ($nodes as $index => $node) {
            $definition = $definitions[$index];
            if (!isset($definition['mesh'])) {
                continue;
            }
            $skin = null;
            if (isset($definition['skin'])) {
                $skinIndex = self::nonnegativeInt($definition['skin'], 'skin index');
                $binding = $bindings[$skinIndex] ??= $this->skinBinding(self::recordAt($skins, $skinIndex, 'skin'), $scene, $skeleton, $nodes);
                $path = $scene->pathTo($skeleton, $node) ?? throw new RuntimeException('Could not resolve an imported skeleton.');
                $skin = [...$binding, '../' . $path];
            }
            $parts = [];
            $this->appendMesh($parts, self::recordAt($meshes, $definition['mesh'], 'mesh'), new Mat4(), $node->name . ' Mesh', $skin);
            foreach ($parts as $part) {
                self::appendNode($scene, $branch, $part, $node);
                $boxes[] = Bounds3D::forNode($part);
            }
        }
        $clips = GltfAnimationImporter::clips($animations, $nodes, $scene, $root, $this->readSamples(...));
        if ($clips !== []) {
            $first = array_key_first($clips);
            $player = new AnimationPlayer();
            $player->configure(['clips' => $clips, 'autoplay' => $first]);
            self::appendNode($scene, $branch, $player, $root);
            $tree = new AnimationTree();
            $clipNames = array_keys($clips);
            $tree->configure(['player' => $player->name, 'states' => array_combine($clipNames, $clipNames), 'initial' => $first,
                'transitions' => [], 'enabled' => false]);
            self::appendNode($scene, $branch, $tree, $root);
        }
        if ($boxes === [] && array_intersect_key($jointNodes, $nodes) === [] && $clips === []) {
            throw new RuntimeException('The glTF scene has no meshes, skeletons, or playable animation tracks.');
        }
        return ['nodes' => $branch, 'bounds' => Bounds3D::enclosing($boxes)];
    }

    private static function appendNode(Scene $scene, array &$branch, Entity $node, Entity $parent): void
    {
        $scene->add($node);
        $scene->reparent($node, $parent);
        $branch[] = [$node, $parent];
    }

    private static function uniqueName(string $label, Entity $parent, array &$names): string
    {
        $label = trim(str_replace(['/', '\\', "\0"], '-', $label));
        $base = in_array($label, ['', '.', '..'], true) ? 'Node3D' : $label;
        $id = spl_object_id($parent);
        $name = $base;
        for ($suffix = 2; isset($names[$id][$name]); ++$suffix) {
            $name = $base . ' ' . $suffix;
        }
        $names[$id][$name] = true;
        return $name;
    }

    /** @return array{list<string>, list<list<float>>} */
    private function skinBinding(array $skin, Scene $scene, Skeleton3D $skeleton, array $nodes): array
    {
        $paths = [];
        foreach (self::indices($skin['joints'] ?? null, 'skin joints') as $index) {
            $bone = $nodes[$index] ?? null;
            $paths[] = $bone instanceof Bone3D ? $scene->pathTo($bone, $skeleton) : null;
        }
        if ($paths === [] || in_array(null, $paths, true)) {
            throw new RuntimeException('The skin references joints outside its imported scene.');
        }
        $inverseBinds = isset($skin['inverseBindMatrices']) ? $this->readSamples($skin['inverseBindMatrices'], 'MAT4')
            : array_fill(0, count($paths), [1, 0, 0, 0, 0, 1, 0, 0, 0, 0, 1, 0, 0, 0, 0, 1]);
        if (count($inverseBinds) !== count($paths)) {
            throw new RuntimeException('The skin needs one inverse bind matrix per joint.');
        }
        return [$paths, $inverseBinds];
    }

    /** @return array{string, ?string} */
    private static function binaryChunks(string $file): array
    {
        $length = strlen($file);
        if ($length < 20 || self::uint($file, 4) !== 2 || self::uint($file, 8) !== $length) {
            throw new RuntimeException('Invalid GLB header.');
        }
        $json = $binary = null;
        for ($offset = 12; $offset < $length;) {
            if ($length - $offset < 8) {
                throw new RuntimeException('Incomplete GLB chunk.');
            }
            $size = self::uint($file, $offset);
            $kind = substr($file, $offset + 4, 4);
            $offset += 8;
            if ($size % 4 !== 0 || $size > $length - $offset || ($json === null && $kind !== 'JSON')) {
                throw new RuntimeException('Invalid GLB chunk.');
            }
            if ($kind === 'JSON' && $json === null) {
                $json = substr($file, $offset, $size);
            } elseif ($kind === "BIN\0" && $binary === null) {
                $binary = substr($file, $offset, $size);
            }
            $offset += $size;
        }
        return [$json ?? throw new RuntimeException('Missing GLB JSON.'), $binary];
    }

    private static function uint(string $data, int $offset): int
    {
        return unpack('V', $data, $offset)[1];
    }

    /** @return list<string> */
    private static function loadBuffers(mixed $records, string $directory, ?string $binary): array
    {
        $buffers = [];
        foreach (self::records($records, 'buffers') as $index => $record) {
            $length = self::nonnegativeInt($record['byteLength'] ?? null, 'buffer length');
            $uri = $record['uri'] ?? null;
            if ($uri === null && $index === 0 && $binary !== null) {
                $bytes = $binary;
            } elseif (is_string($uri) && preg_match('/\Adata:[^,]*;base64,/i', $uri, $prefix)) {
                $bytes = base64_decode(substr($uri, strlen($prefix[0])), true);
            } elseif (is_string($uri)) {
                $relative = rawurldecode($uri);
                if ($relative === '' || str_contains($relative, "\0") || str_contains($relative, ':') || str_starts_with($relative, '/')) {
                    throw new RuntimeException('Use a local glTF buffer next to the model.');
                }
                $target = realpath($directory . DIRECTORY_SEPARATOR . $relative);
                $prefix = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                $bytes = $target !== false && str_starts_with($target, $prefix) && is_file($target)
                    ? @file_get_contents($target) : false;
            } else {
                $bytes = false;
            }
            if ($bytes === false || $length > strlen($bytes)) {
                throw new RuntimeException('Missing or incomplete glTF buffer.');
            }
            $buffers[] = substr($bytes, 0, $length);
        }
        return $buffers;
    }

    /** @return list<MeshInstance3D> */
    private function instances(): array
    {
        $nodes = self::records($this->document['nodes'] ?? [], 'nodes');
        $meshes = self::records($this->document['meshes'] ?? [], 'meshes');
        $scenes = self::records($this->document['scenes'] ?? [], 'scenes');
        $rootTransform = $this->rootTransform ?? new Mat4();
        $instances = [];
        if ($nodes === [] && $scenes === []) {
            foreach ($meshes as $index => $mesh) {
                $this->appendMesh($instances, $mesh, $rootTransform, 'Mesh ' . ($index + 1));
            }
        } else {
            $matrices = [];
            foreach ($this->hierarchy($nodes) as [$index, $node, $parent]) {
                $parentMatrix = $parent === null ? $rootTransform : $matrices[$parent];
                $world = $parentMatrix * self::transform($node);
                $matrices[$index] = $world;
                if (isset($node['mesh'])) {
                    $label = $node['name'] ?? ('Mesh ' . ($index + 1));
                    $this->appendMesh($instances, self::recordAt($meshes, $node['mesh'], 'mesh'), $world, is_string($label) ? $label : 'Mesh');
                }
            }
        }
        if ($instances === []) {
            throw new RuntimeException('The glTF scene has no triangle meshes.');
        }
        return $instances;
    }

    /** @return Generator<int, array{int, array, ?int}> */
    private function hierarchy(array $nodes): Generator
    {
        $scenes = self::records($this->document['scenes'] ?? [], 'scenes');
        $roots = $scenes === [] ? self::rootNodes($nodes)
            : self::indices(self::recordAt($scenes, $this->document['scene'] ?? 0, 'scene')['nodes'] ?? [], 'scene roots');
        $stack = array_map(static fn (int $node): array => [$node, null], array_reverse($roots));
        $visited = [];
        while ($stack !== []) {
            [$index, $parent] = array_pop($stack);
            if (isset($visited[$index])) {
                throw new RuntimeException('The glTF scene tree repeats a node.');
            }
            $visited[$index] = true;
            $node = self::recordAt($nodes, $index, 'node');
            yield [$index, $node, $parent];
            foreach (array_reverse(self::indices($node['children'] ?? [], 'children')) as $child) {
                $stack[] = [$child, $index];
            }
        }
    }

    private static function rootNodes(array $nodes): array
    {
        $children = [];
        foreach ($nodes as $node) {
            foreach (self::indices($node['children'] ?? [], 'children') as $index) {
                $children[$index] = true;
            }
        }
        return array_keys(array_diff_key($nodes, $children));
    }

    private static function transform(array $node): Mat4
    {
        if (isset($node['matrix'])) {
            return Mat4::fromArray(self::numbers($node['matrix'], 16, 'node matrix'));
        }
        $translation = self::numbers($node['translation'] ?? [0, 0, 0], 3, 'translation');
        [$x, $y, $z, $w] = self::numbers($node['rotation'] ?? [0, 0, 0, 1], 4, 'rotation');
        $matrix = new Mat4();
        $matrix->translate(new Vec3(...$translation));
        $matrix = $matrix * Quat::normalized(new Quat($w, $x, $y, $z))->mat4();
        $matrix->scale(new Vec3(...self::numbers($node['scale'] ?? [1, 1, 1], 3, 'scale')));
        return $matrix;
    }

    private static function applyNodeTransform(Entity $node, array $definition): void
    {
        if (isset($definition['matrix'])) {
            self::applyMatrix($node, self::transform($definition));
            return;
        }
        $node->position = new Vec3(...self::numbers($definition['translation'] ?? [0, 0, 0], 3, 'translation'));
        $node->scale = new Vec3(...self::numbers($definition['scale'] ?? [1, 1, 1], 3, 'scale'));
        [$x, $y, $z, $w] = self::numbers($definition['rotation'] ?? [0, 0, 0, 1], 4, 'rotation');
        $node->setRotationMatrix(Quat::normalized(new Quat($w, $x, $y, $z))->mat4());
    }

    private static function applyMatrix(Entity $node, Mat4 $matrix): void
    {
        // PHP-GLFW exposes the matrix's transformed basis vectors through row().
        $position = $matrix->row(3);
        $node->position = new Vec3($position->x, $position->y, $position->z);
        $reflection = $matrix->determinant() < 0.0 ? -1.0 : 1.0;
        $basis = new Mat4();
        $scales = $axes = [];
        foreach ([0, 1, 2] as $index) {
            $column = $matrix->row($index);
            $axis = new Vec3($column->x, $column->y, $column->z);
            $scale = $axis->length() * ($index === 0 ? $reflection : 1.0);
            $scales[] = $scale;
            if ($scale !== 0.0) {
                $axes[$index] = $axis * (1.0 / $scale);
            }
        }
        $node->scale = new Vec3(...$scales);
        $missing = array_values(array_diff([0, 1, 2], array_keys($axes)));
        if (count($missing) === 2) {
            $axis = reset($axes);
            $ref = abs($axis->x) < 0.9 ? new Vec3(1, 0, 0) : new Vec3(0, 1, 0);
            $orthogonal = Vec3::cross($axis, $ref);
            $orthogonal->normalize();
            $axes[array_shift($missing)] = $orthogonal;
        }
        if (count($missing) === 1) {
            $index = $missing[0];
            $axes[$index] = Vec3::cross($axes[($index + 1) % 3], $axes[($index + 2) % 3]);
        }
        foreach ($axes as $index => $axis) {
            $basis->setRow($index, new Vec4($axis->x, $axis->y, $axis->z, 0));
        }
        $node->setRotationMatrix($basis);
    }

    /**
     * @param list<MeshInstance3D|SkinnedMesh3D> $instances
     * @param array{list<string>, list<list<float>>, string}|null $skin
     */
    private function appendMesh(array &$instances, array $mesh, Mat4 $world, string $label, ?array $skin = null): void
    {
        $flipped = $world->determinant() < 0.0;
        foreach (self::records($mesh['primitives'] ?? [], 'primitives') as $primitive) {
            if (($primitive['mode'] ?? 4) !== 4) {
                throw new RuntimeException('glTF import supports triangle primitives.');
            }
            $positions = $this->accessor($primitive['attributes']['POSITION'] ?? null, ['VEC3'], [5126]);
            $colors = isset($primitive['attributes']['COLOR_0'])
                ? $this->accessor($primitive['attributes']['COLOR_0'], ['VEC3', 'VEC4'], [5121, 5123, 5126]) : null;
            $definition = isset($primitive['material'])
                ? self::recordAt($this->document['materials'] ?? [], $primitive['material'], 'material') : [];
            $pbr = $definition['pbrMetallicRoughness'] ?? [];
            $texture = $this->resolveImage !== null ? ($pbr['baseColorTexture'] ?? null) : null;
            if (!is_array($pbr) || ($texture !== null && !is_array($texture))) {
                throw new RuntimeException('Invalid glTF material.');
            }
            $uvSet = 'TEXCOORD_' . self::nonnegativeInt($texture['texCoord'] ?? 0, 'texture UV set');
            $texcoords = isset($primitive['attributes'][$uvSet])
                ? $this->accessor($primitive['attributes'][$uvSet], ['VEC2'], [5121, 5123, 5126]) : null;
            $indices = isset($primitive['indices']) ? $this->accessor($primitive['indices'], ['SCALAR'], [5121, 5123, 5125]) : null;
            $count = $indices[0] ?? $positions[0];
            if ($count % 3 !== 0 || ($colors !== null && $colors[0] !== $positions[0])
                || ($texcoords !== null && $texcoords[0] !== $positions[0])) {
                throw new RuntimeException('Incomplete glTF triangle data.');
            }
            $material = $this->material($pbr, $texcoords !== null ? $texture : null);
            $name = $definition['name'] ?? null;
            if ($material->albedoTexturePath === null && is_string($name)) {
                $material = $this->fallbackMaterials[$name] ?? $material;
            }
            $vertexWeights = $skin === null ? [] : $this->vertexWeights($primitive['attributes'], $positions[0], count($skin[0]));
            $vertices = $uvs = $weights = [];
            $corners = $flipped ? [0, 2, 1] : [0, 1, 2];
            for ($triangle = 0; $triangle < $count; $triangle += 3) {
                foreach ($corners as $corner) {
                    $row = $triangle + $corner;
                    $index = $indices === null ? $row : self::sample($indices, $row)[0];
                    [$x, $y, $z] = self::sample($positions, $index);
                    $point = $world * new Vec4($x, $y, $z, 1.0);
                    $color = $colors === null ? [1.0, 1.0, 1.0] : self::sample($colors, $index);
                    if ($colors !== null) {
                        foreach ([0, 1, 2] as $axis) {
                            $color[$axis] = max(0.0, min(1.0, $color[$axis] / $colors[4])) ** (1.0 / 2.2) * $material->albedo[$axis];
                        }
                    }
                    array_push($vertices, $point->x, $point->y, $point->z, $color[0], $color[1], $color[2]);
                    if ($skin !== null) {
                        $weights[] = $vertexWeights[$index];
                    }
                    if ($texcoords !== null) {
                        [$u, $v] = self::sample($texcoords, $index);
                        // glTF uses the top of the image as its V origin.
                        array_push($uvs, $u / $texcoords[4], 1.0 - $v / $texcoords[4]);
                    }
                }
            }
            $label = trim(str_replace('/', '-', $label));
            $label = in_array($label, ['', '.', '..'], true) ? 'Mesh' : $label;
            $geometry = new Mesh($vertices, $texcoords === null ? null : $uvs);
            $parts = $skin === null ? [$geometry] : self::skinParts($geometry, $weights, $skin[0], $skin[1]);
            foreach ($parts as $part) {
                $name = $label . ' ' . (count($instances) + 1);
                $instance = $part instanceof Skin3D ? new SkinnedMesh3D($part, $skin[2], $name) : new MeshInstance3D($part, $name);
                $instance->material = $colors === null || $material->albedoTexturePath !== null ? $material : null;
                $instances[] = $instance;
            }
        }
    }

    /** @return list<list<array{int, float}>> */
    private function vertexWeights(array $attributes, int $count, int $jointCount): array
    {
        $sets = [];
        foreach ($attributes as $name => $index) {
            if (preg_match('/^JOINTS_([0-9]+)$/D', (string) $name, $matches) !== 1) {
                continue;
            }
            $joints = $this->accessor($index, ['VEC4'], [5121, 5123], jointIndices: true);
            $weights = $this->accessor($attributes['WEIGHTS_' . $matches[1]] ?? null, ['VEC4'], [5121, 5123, 5126]);
            if ($joints[0] !== $count || $weights[0] !== $count) {
                throw new RuntimeException('Skin influence accessors must match the mesh vertex count.');
            }
            $sets[] = [$joints, $weights];
        }
        if ($sets === []) {
            throw new RuntimeException('A skinned primitive needs joint indices and weights.');
        }

        $result = [];
        for ($vertex = 0; $vertex < $count; ++$vertex) {
            $influences = [];
            foreach ($sets as [$joints, $weights]) {
                $ids = self::sample($joints, $vertex);
                foreach (self::sample($weights, $vertex) as $axis => $weight) {
                    if (!is_finite($weight) || $weight < 0) {
                        throw new RuntimeException('Skin weights must be finite and nonnegative.');
                    }
                    if ($weight > 0) {
                        $joint = $ids[$axis];
                        if ($joint >= $jointCount) {
                            throw new RuntimeException('Skin weight references an invalid joint.');
                        }
                        $influences[$joint] = ($influences[$joint] ?? 0.0) + $weight / $weights[4];
                    }
                }
            }
            arsort($influences, SORT_NUMERIC);
            $strongest = [];
            foreach (array_slice($influences, 0, 4, preserve_keys: true) as $joint => $weight) {
                $strongest[] = [$joint, $weight];
            }
            $result[] = $strongest;
        }
        return $result;
    }

    /** @return Generator<int, Mesh|Skin3D> */
    private static function skinParts(Mesh $mesh, array $weights, array $paths, array $inverseBinds): Generator
    {
        $palette = [];
        $start = 0;
        $count = count($weights);
        for ($vertex = 0; $vertex < $count; $vertex += 3) {
            $used = [];
            foreach (array_slice($weights, $vertex, 3) as $influences) {
                foreach ($influences as [$joint]) {
                    $used[$joint] = true;
                }
            }
            if (count($palette + $used) > Skin3D::MAX_JOINTS) {
                yield self::skinPart($mesh, $weights, $paths, $inverseBinds, $palette, $start, $vertex - $start);
                $palette = [];
                $start = $vertex;
            }
            $palette += $used;
        }
        yield self::skinPart($mesh, $weights, $paths, $inverseBinds, $palette, $start, $count - $start);
    }

    private static function skinPart(Mesh $mesh, array $weights, array $paths, array $inverseBinds, array $palette, int $start, int $count): Mesh|Skin3D
    {
        if ($start !== 0 || $count !== count($weights)) {
            $mesh = new Mesh(array_slice($mesh->vertices, $start * Mesh::COMPONENTS_PER_VERTEX, $count * Mesh::COMPONENTS_PER_VERTEX),
                $mesh->texcoords === null ? null : array_slice($mesh->texcoords, $start * 2, $count * 2));
            $weights = array_slice($weights, $start, $count);
        }
        if ($palette === []) {
            return $mesh;
        }
        $indices = array_keys($palette);
        $localIndex = array_flip($indices);
        $weights = array_map(static fn (array $influences): array => array_map(
            static fn (array $influence): array => [$localIndex[$influence[0]], $influence[1]], $influences,
        ), $weights);
        return new Skin3D($mesh, array_map(static fn (int $index): string => $paths[$index], $indices), $weights,
            array_map(static fn (int $index): array => $inverseBinds[$index], $indices));
    }

    private function material(array $pbr, ?array $texture): Material3D
    {
        $rgba = self::numbers($pbr['baseColorFactor'] ?? [1, 1, 1, 1], 4, 'base color');
        $albedo = array_map(static fn (float $channel): float => max(0.0, min(1.0, $channel)) ** (1.0 / 2.2), array_slice($rgba, 0, 3));
        [$roughness, $metallic] = self::numbers([$pbr['roughnessFactor'] ?? 1, $pbr['metallicFactor'] ?? 1], 2, 'material factors');
        if ($texture === null || $this->resolveImage === null) {
            return new Material3D($albedo, $roughness, $metallic);
        }

        $entry = self::recordAt($this->document['textures'] ?? [], $texture['index'] ?? null, 'texture');
        $index = self::nonnegativeInt($entry['source'] ?? null, 'image index');
        if (!array_key_exists($index, $this->imagePaths)) {
            $image = self::recordAt($this->document['images'] ?? [], $index, 'image');
            $uri = is_string($image['uri'] ?? null) ? $image['uri'] : null;
            $this->imagePaths[$index] = ($this->resolveImage)($uri, $this->embeddedImage($image, $uri));
        }
        $sampler = isset($entry['sampler']) ? self::recordAt($this->document['samplers'] ?? [], $entry['sampler'], 'sampler') : [];
        $clamp = ($sampler['wrapS'] ?? null) === 33071 && ($sampler['wrapT'] ?? null) === 33071;
        return new Material3D($albedo, $roughness, $metallic, albedoTexturePath: $this->imagePaths[$index], albedoTextureClamp: $clamp);
    }

    private function embeddedImage(array $image, ?string $uri): ?string
    {
        if ($uri !== null) {
            return preg_match('/\Adata:image\/(?:png|jpeg);base64,/i', $uri, $prefix) === 1
                ? (base64_decode(substr($uri, strlen($prefix[0])), true) ?: null) : null;
        }
        if (!isset($image['bufferView'])) {
            return null;
        }
        $view = self::recordAt($this->document['bufferViews'] ?? [], $image['bufferView'], 'image buffer view');
        $buffer = $this->buffers[self::nonnegativeInt($view['buffer'] ?? null, 'buffer index')] ?? '';
        $offset = self::nonnegativeInt($view['byteOffset'] ?? 0, 'image offset');
        $length = self::nonnegativeInt($view['byteLength'] ?? null, 'image length');
        return $offset <= strlen($buffer) && $length <= strlen($buffer) - $offset
            ? substr($buffer, $offset, $length) : null;
    }

    /** @return array{int, string, int, int, int, string} Count, buffer, start, stride, normalization divisor, unpack format. */
    private function accessor(mixed $index, array $types, array $components, bool $jointIndices = false): array
    {
        $accessor = self::recordAt($this->document['accessors'] ?? [], $index, 'accessor');
        $type = $accessor['type'] ?? null;
        $component = $accessor['componentType'] ?? null;
        if (!in_array($type, $types, true) || !in_array($component, $components, true) || isset($accessor['sparse'])) {
            throw new RuntimeException('Unsupported glTF accessor encoding.');
        }
        $view = self::recordAt($this->document['bufferViews'] ?? [], $accessor['bufferView'] ?? null, 'buffer view');
        $buffer = $this->buffers[self::nonnegativeInt($view['buffer'] ?? null, 'buffer index')] ?? throw new RuntimeException('Missing glTF buffer.');
        $width = match ($type) { 'VEC2' => 2, 'VEC3' => 3, 'VEC4' => 4, 'MAT4' => 16, default => 1 };
        [$bytes, $format, $divisor] = match ($component) {
            5121 => [1, 'C', 255], 5123 => [2, 'v', 65535], 5125 => [4, 'V', 1], 5126 => [4, 'g', 1],
        };
        if (!$jointIndices && $width > 1 && $divisor > 1 && ($accessor['normalized'] ?? false) !== true) {
            throw new RuntimeException('Integer glTF colors and UVs must be normalized.');
        }
        $item = $width * $bytes;
        $stride = self::nonnegativeInt($view['byteStride'] ?? $item, 'accessor stride');
        $count = self::nonnegativeInt($accessor['count'] ?? null, 'accessor count');
        $start = self::nonnegativeInt($view['byteOffset'] ?? 0, 'buffer view offset');
        $offset = self::nonnegativeInt($accessor['byteOffset'] ?? 0, 'accessor offset');
        $limit = self::nonnegativeInt($view['byteLength'] ?? null, 'buffer view length');
        if ($stride < $item || $count === 0 || $start > strlen($buffer) || $limit > strlen($buffer) - $start
            || $offset > $limit - $item || $count - 1 > intdiv($limit - $offset - $item, $stride)) {
            throw new RuntimeException('glTF accessor exceeds its buffer view.');
        }
        return [$count, $buffer, $start + $offset, $stride, $divisor, $format . $width];
    }

    /** @return list<list<float>> */
    private function readSamples(mixed $index, string $type): array
    {
        $accessor = $this->accessor($index, [$type], [5126]);
        $samples = [];
        for ($index = 0; $index < $accessor[0]; ++$index) {
            $sample = self::sample($accessor, $index);
            foreach ($sample as $value) {
                if (!is_finite($value)) {
                    throw new RuntimeException('Animation and skin data must be finite.');
                }
            }
            $samples[] = $sample;
        }
        return $samples;
    }

    private static function sample(array $accessor, int $index): array
    {
        [$count, $buffer, $start, $stride, , $format] = $accessor;
        if ($index < 0 || $index >= $count) {
            throw new RuntimeException('glTF vertex index out of range.');
        }
        return array_values(unpack($format, $buffer, $start + $index * $stride));
    }

    private static function recordAt(mixed $records, mixed $index, string $name): array
    {
        if (!is_array($records) || !is_int($index) || $index < 0 || !is_array($records[$index] ?? null)) {
            throw new RuntimeException('Invalid glTF ' . $name . ' reference.');
        }
        return $records[$index];
    }

    private static function entries(mixed $values, string $name): array
    {
        if (!is_array($values) || !array_is_list($values)) {
            throw new RuntimeException('Invalid glTF ' . $name . '.');
        }
        return $values;
    }

    private static function records(mixed $values, string $name): array
    {
        $values = self::entries($values, $name);
        foreach ($values as $record) {
            if (!is_array($record)) {
                throw new RuntimeException('Invalid entry in glTF ' . $name . '.');
            }
        }
        return $values;
    }

    private static function indices(mixed $values, string $name): array
    {
        return array_map(static fn (mixed $index): int => self::nonnegativeInt($index, $name), self::entries($values, $name));
    }

    private static function nonnegativeInt(mixed $value, string $name): int
    {
        if (!is_int($value) || $value < 0) {
            throw new RuntimeException('Invalid glTF ' . $name . '.');
        }
        return $value;
    }

    private static function numbers(mixed $values, int $size, string $name): array
    {
        $list = self::entries($values, $name);
        if (count($list) !== $size) {
            throw new RuntimeException('Invalid glTF ' . $name . ' length.');
        }
        foreach ($list as $value) {
            if ((!is_int($value) && !is_float($value)) || !is_finite($value)) {
                throw new RuntimeException('Invalid glTF ' . $name . ' component.');
            }
        }
        return array_map(floatval(...), $list);
    }
}
