<?php

declare(strict_types=1);

namespace GameEngine\Scene;

use InvalidArgumentException;

/** A graph of three-channel values that supplies a material's surface color. */
final class VisualShader
{
    public const INPUTS = [
        'Albedo' => 0, 'Color' => 0, 'World' => 0, 'Time' => 0,
        'Multiply' => 2, 'Mix' => 3, 'Sine' => 1, 'Noise' => 1, 'Output' => 1,
    ];
    private readonly string $generatedSource;

    /** @param list<array{id: int, type: string, x: int, y: int, inputs: list<?int>, color?: array}> $nodes */
    public function __construct(public readonly array $nodes)
    {
        $byId = [];
        $output = null;
        foreach ($nodes as $node) {
            if (!is_array($node) || !is_int($node['id'] ?? null) || $node['id'] < 0 || isset($byId[$node['id']])
                || !is_string($node['type'] ?? null) || !isset(self::INPUTS[$node['type']])
                || !is_int($node['x'] ?? null) || !is_int($node['y'] ?? null)
                || !is_array($node['inputs'] ?? null) || !array_is_list($node['inputs'])
                || count($node['inputs']) !== self::INPUTS[$node['type']]) {
                throw new InvalidArgumentException('The visual shader contains an invalid node.');
            }
            if ($node['type'] === 'Output') {
                if ($output !== null) {
                    throw new InvalidArgumentException('Use one Output node.');
                }
                $output = $node['id'];
            }
            $byId[$node['id']] = $node;
        }
        if ($output === null) {
            throw new InvalidArgumentException('The graph needs an Output node.');
        }
        $ordered = [];
        foreach ($byId as $id => $node) {
            self::visit($id, $byId, [], $ordered);
        }
        // Only evaluate the nodes connected to Output.
        $ordered = [];
        self::visit($output, $byId, [], $ordered);
        $statements = [];
        foreach ($ordered as $id => $node) {
            $args = array_map(static fn (?int $input): string => $input === null ? 'albedo' : ('value' . $input), $node['inputs']);
            $expression = match ($node['type']) {
                'Albedo' => 'albedo',
                'World' => 'world',
                'Time' => 'vec3(time)',
                'Color' => self::color($node['color'] ?? [0.3, 0.6, 0.9]),
                'Multiply' => $args[0] . ' * ' . $args[1],
                'Mix' => 'mix(' . $args[0] . ', ' . $args[1] . ', clamp(' . $args[2] . ', 0.0, 1.0))',
                'Sine' => 'sin(' . $args[0] . ') * 0.5 + 0.5',
                'Noise' => 'vec3(fract(sin(dot(floor(' . $args[0] . ' * 12.0), vec3(12.9898, 78.233, 37.719))) * 43758.5453))',
                'Output' => $args[0],
            };
            $statements[] = $id === $output ? 'return ' . $expression . ';' : 'vec3 value' . $id . ' = ' . $expression . ';';
        }
        $this->generatedSource = "vec3 surface(vec3 albedo, vec3 world, vec3 normal, float time) {\n    "
            . implode("\n    ", $statements) . "\n}\n";
    }

    public static function starter(): self
    {
        return new self([
            ['id' => 1, 'type' => 'Albedo', 'x' => 80, 'y' => 140, 'inputs' => []],
            ['id' => 2, 'type' => 'Output', 'x' => 380, 'y' => 140, 'inputs' => [1]],
        ]);
    }

    public function source(): string
    {
        return $this->generatedSource;
    }

    private static function visit(int $id, array $nodes, array $visiting, array &$ordered): void
    {
        if (isset($visiting[$id])) {
            throw new InvalidArgumentException('The visual shader has a connection cycle.');
        }
        if (isset($ordered[$id])) {
            return;
        }
        $visiting[$id] = true;
        foreach ($nodes[$id]['inputs'] as $input) {
            if ($input === null) {
                continue;
            }
            if (!is_int($input) || !isset($nodes[$input]) || $nodes[$input]['type'] === 'Output') {
                throw new InvalidArgumentException('A shader input references an invalid output port.');
            }
            self::visit($input, $nodes, $visiting, $ordered);
        }
        $ordered[$id] = $nodes[$id];
    }

    private static function color(mixed $color): string
    {
        if (!is_array($color) || !array_is_list($color) || count($color) !== 3) {
            throw new InvalidArgumentException('A Color node needs three channels.');
        }
        foreach ($color as $channel) {
            if ((!is_int($channel) && !is_float($channel)) || !is_finite($channel) || $channel < 0.0 || $channel > 1.0) {
                throw new InvalidArgumentException('Color channels use the 0 to 1 range.');
            }
        }
        return sprintf('vec3(%.6F, %.6F, %.6F)', ...$color);
    }
}
