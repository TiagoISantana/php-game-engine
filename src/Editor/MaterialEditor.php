<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Input;
use GameEngine\Project\AssetPath;
use GameEngine\Rendering\Hud;
use GameEngine\Rendering\Renderer;
use GameEngine\Rendering\TextureImage;
use GameEngine\Scene\Material3D;
use GameEngine\Scene\VisualShader;
use GL\VectorGraphics\VGContext;
use RuntimeException;

/** @internal Material editing before committing a scene property change. */
final class MaterialEditor
{
    private const PARAMETERS = ['Red', 'Green', 'Blue', 'Roughness', 'Metallic', 'Emission'];
    private const HEIGHT = 397;
    /** @var list<float> */
    private array $values;
    private ?string $source;
    private ?VisualShader $graph;
    private ?string $texturePath;
    private bool $textureClamp;
    /** @var array{float, float, float, float} */
    private array $uvTransform;
    private ?int $drag = null;
    private ?CodeEditor $codeEditor = null;
    private ?VisualShaderEditor $graphEditor = null;
    private TextDialog|ToolForm|null $textureDialog = null;
    private bool $newMaterial;
    private Material3D $resource;

    /** @param Closure(?Material3D): void $apply @param Closure(Material3D): void $copy @param Closure(): ?Material3D $paste */
    public function __construct(
        ?Material3D $material,
        private readonly Closure $apply,
        private readonly Closure $copy,
        private readonly Closure $paste,
        private readonly string $directory,
    ) {
        $this->load($material ?? new Material3D());
        $this->newMaterial = $material === null;
    }

    private function load(Material3D $material): void
    {
        $this->resource = $material;
        $this->values = [...$material->albedo, $material->roughness, $material->metallic, $material->emission];
        $this->source = $material->shaderSource;
        $this->graph = $material->visualShader;
        $this->texturePath = $material->albedoTexturePath;
        $this->textureClamp = $material->albedoTextureClamp;
        $this->uvTransform = $material->albedoUvTransform;
    }

    private function material(): Material3D
    {
        $material = $this->resource;
        if ($this->values !== [...$material->albedo, $material->roughness, $material->metallic, $material->emission]
            || $this->source !== $material->shaderSource || $this->graph !== $material->visualShader
            || $this->texturePath !== $material->albedoTexturePath || $this->textureClamp !== $material->albedoTextureClamp
            || $this->uvTransform !== $material->albedoUvTransform) {
            $this->resource = new Material3D(array_slice($this->values, 0, 3), $this->values[3], $this->values[4], $this->values[5],
                $this->source, $this->graph, $this->texturePath, $this->textureClamp,
                $this->uvTransform);
        }
        return $this->resource;
    }

    public function update(Input $input, int $width, int $height): bool
    {
        if ($this->textureDialog !== null) {
            if ($this->textureDialog->update($input, $width, $height)) {
                $this->textureDialog = null;
            }
            return false;
        }
        if ($this->codeEditor !== null) {
            if ($this->codeEditor->update($input, $width, $height)) {
                $this->codeEditor = null;
            }
            return false;
        }
        if ($this->graphEditor !== null) {
            if ($this->graphEditor->update($input, $width, $height)) {
                $this->graphEditor = null;
            }
            return false;
        }
        if (!$input->isFocused()) {
            $this->drag = null;
            return false;
        }
        if ($input->wasPressed(GLFW_KEY_ESCAPE)) {
            return true;
        }
        foreach ($input->keyPresses() as [$key, $modifiers]) {
            if (($modifiers & (GLFW_MOD_SUPER | GLFW_MOD_CONTROL)) === 0) {
                continue;
            }
            if ($key === GLFW_KEY_C) {
                ($this->copy)($this->material());
            } elseif ($key === GLFW_KEY_V && ($resource = ($this->paste)()) !== null) {
                $this->load($resource);
                $this->newMaterial = false;
            } elseif ($key === GLFW_KEY_S) {
                ($this->apply)($this->material());
                return true;
            }
        }
        [$left, $top, $panelWidth] = $this->panel($width, $height);
        foreach ($input->mousePresses(GLFW_MOUSE_BUTTON_LEFT) as [$x, $y]) {
            foreach ($this->buttons($left, $top, $panelWidth) as $label => [$buttonX, $buttonY, $buttonWidth]) {
                if ($x >= $buttonX && $x < $buttonX + $buttonWidth && $y >= $buttonY && $y < $buttonY + 26) {
                    return $this->press($label);
                }
            }
            if ($x >= $left + 136 && $x <= $left + $panelWidth - 18 && $y >= $top + 58 && $y < $top + 238) {
                $this->drag = (int) floor(($y - $top - 58) / 30);
                $this->setSlider($x, $left, $panelWidth);
            }
        }
        if ($this->drag !== null) {
            if ($input->isMouseDown(GLFW_MOUSE_BUTTON_LEFT)) {
                $this->setSlider($input->cursorPosition()[0], $left, $panelWidth);
            } else {
                $this->drag = null;
            }
        }
        return false;
    }

    private function press(string $label): bool
    {
        switch ($label) {
            case 'Apply':
                ($this->apply)($this->material());
                return true;
            case 'Remove':
                ($this->apply)(null);
                return true;
            case 'Close':
                return true;
            case 'Load Texture':
                $this->chooseTexture();
                break;
            case 'Clear Texture':
                $this->texturePath = null;
                $this->textureClamp = false;
                $this->uvTransform = Material3D::DEFAULT_UV_TRANSFORM;
                break;
            case 'Texture UVs':
                $this->editTextureCoordinates();
                break;
            case 'GLSL':
                $this->codeEditor = new CodeEditor('Surface', $this->material()->shader() ?? Renderer::SURFACE_TEMPLATE,
                    function (string $source): void {
                        $this->source = $source;
                        $this->graph = null;
                    }, 'GLSL', Renderer::checkSurfaceShader(...));
                break;
            case 'Visual Shader':
                $this->graphEditor = new VisualShaderEditor($this->graph ?? VisualShader::starter(), function (VisualShader $graph): void {
                    $this->graph = $graph;
                    $this->source = null;
                });
                break;
            case 'Clear Shader':
                $this->source = $this->graph = null;
                break;
        }
        return false;
    }

    private function editTextureCoordinates(): void
    {
        [$u, $v, $x, $y] = $this->uvTransform;
        $this->textureDialog = new ToolForm('Albedo Texture Coordinates', [
            'u' => ['U Scale', AnimationUi::number($u), 'Horizontal texture scale'],
            'v' => ['V Scale', AnimationUi::number($v), 'Vertical texture scale'],
            'x' => ['U Offset', AnimationUi::number($x), 'Horizontal texture offset'],
            'y' => ['V Offset', AnimationUi::number($y), 'Vertical texture offset'],
            'wrap' => ['Texture Outside the UV Range', $this->textureClamp ? 'clamp' : 'repeat',
                ['repeat' => 'Repeat', 'clamp' => 'Clamp']],
        ], function (array $set): ?string {
            $transform = [];
            foreach (['u', 'v', 'x', 'y'] as $key) {
                if (!is_numeric($set[$key]) || !is_finite((float) $set[$key]) || abs((float) $set[$key]) > 3.4e38) {
                    throw new RuntimeException('Enter finite texture coordinates.');
                }
                $transform[] = (float) $set[$key];
            }
            $this->uvTransform = $transform;
            $this->textureClamp = $set['wrap'] === 'clamp';
            return null;
        });
    }

    private function chooseTexture(): void
    {
        $notice = '';
        if (MacFilePicker::isAvailable()) {
            try {
                $directory = $this->texturePath === null ? $this->directory : dirname($this->texturePath);
                $path = MacFilePicker::choose('Choose a PNG, JPEG, BMP, GIF or XCF albedo texture', $directory);
                if ($path !== null) {
                    $this->assignTexture($path);
                }
                return;
            } catch (RuntimeException $error) {
                $notice = $error->getMessage();
            }
        }
        $this->textureDialog = new TextDialog('Load Albedo Texture', 'PNG, JPEG, BMP, GIF or XCF', 'Load',
            $this->assignTexture(...), path: $this->texturePath ?? '', notice: $notice);
    }

    private function assignTexture(string $path): void
    {
        $path = AssetPath::absolute($path, $this->directory);
        $path = ImportedTexture::fromPath($path, $this->directory);
        TextureImage::load($path);
        if ($this->newMaterial && array_slice($this->values, 0, 3) === Material3D::DEFAULT_ALBEDO) {
            array_splice($this->values, 0, 3, [1.0, 1.0, 1.0]);
        }
        $this->texturePath = $path;
    }

    private function setSlider(float $x, int $left, int $panelWidth): void
    {
        $fraction = max(0.0, min(1.0, ($x - $left - 136) / max(1, $panelWidth - 154)));
        $this->values[$this->drag] = $fraction * ($this->drag === 5 ? 8.0 : 1.0);
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        if ($this->codeEditor !== null) {
            $this->codeEditor->draw($context, $width, $height);
            return;
        }
        if ($this->graphEditor !== null) {
            $this->graphEditor->draw($context, $width, $height);
            return;
        }
        self::rect($context, 0, 0, $width, $height, [5, 8, 14, 155]);
        [$left, $top, $panelWidth] = $this->panel($width, $height);
        $context->save();
        $context->scissor($left, $top, $panelWidth, self::HEIGHT);
        self::rect($context, $left, $top, $panelWidth, self::HEIGHT, [32, 39, 51, 255]);
        Hud::drawBitmapText($context, 'Material', $left + 16, $top + 16, 2);
        $rgb = array_map(static fn (float $value): int => (int) round($value * 255), array_slice($this->values, 0, 3));
        self::rect($context, $left + $panelWidth - 56, $top + 13, 38, 20, [...$rgb, 255]);
        $shader = $this->graph !== null ? 'Visual Shader active' : ($this->source !== null ? 'GLSL shader active' : 'Standard surface');
        Hud::drawBitmapText($context, $shader, $left + 16, $top + 37, 2, [153, 177, 209, 255]);
        foreach (self::PARAMETERS as $index => $parameter) {
            $y = $top + 58 + $index * 30;
            $x = $left + 136;
            $track = max(1, $panelWidth - 154);
            $fraction = $this->values[$index] / ($index === 5 ? 8.0 : 1.0);
            Hud::drawBitmapText($context, $parameter, $left + 16, $y + 7, 2);
            self::rect($context, $x, $y + 8, $track, 6, [52, 62, 77, 255]);
            self::rect($context, $x, $y + 8, (int) round($track * $fraction), 6, [95, 162, 237, 255]);
            Hud::drawBitmapText($context, sprintf('%.2f', $this->values[$index]), $x, $y + 17, 1, [158, 181, 210, 255]);
        }
        AnimationUi::text($context, $this->texturePath === null ? 'No albedo texture' : 'Albedo texture - ' . basename($this->texturePath),
            $left + 16, $top + 244, $panelWidth - 32, AnimationUi::MUTED);
        foreach ($this->buttons($left, $top, $panelWidth) as $label => [$x, $y, $buttonWidth]) {
            self::rect($context, $x, $y, $buttonWidth, 26, $label === 'Apply' ? [44, 95, 157, 255] : [54, 65, 82, 255]);
            Hud::drawBitmapText($context, $label, $x + 8, $y + 8, 2);
        }
        $context->restore();
        $this->textureDialog?->draw($context, $width, $height);
    }

    /** @return array{int, int, int} */
    private function panel(int $width, int $height): array
    {
        $panelWidth = min(480, max(1, $width - 20));
        return [intdiv($width - $panelWidth, 2), max(0, intdiv($height - self::HEIGHT, 2)), $panelWidth];
    }

    /** @return array<string, array{int, int, int}> */
    private function buttons(int $left, int $top, int $width): array
    {
        $buttons = [
            'Load Texture' => [$left + 16, $top + 262, 114],
            'GLSL' => [$left + 16, $top + 305, 54],
            'Visual Shader' => [$left + 77, $top + 305, 122],
            'Clear Shader' => [$left + 207, $top + 305, 114],
            'Remove' => [$left + 16, $top + 353, 68],
            'Close' => [$left + $width - 146, $top + 353, 58],
            'Apply' => [$left + $width - 78, $top + 353, 62],
        ];
        if ($this->texturePath !== null) {
            $buttons['Clear Texture'] = [$left + 138, $top + 262, 122];
            $buttons['Texture UVs'] = [$left + 268, $top + 262, 110];
        }
        return $buttons;
    }

    private static function rect(VGContext $context, int $x, int $y, int $w, int $h, array $color): void
    {
        $context->beginPath();
        $context->roundedRect($x, $y, $w, $h, 4);
        $context->fillColori(...$color);
        $context->fill();
    }
}
