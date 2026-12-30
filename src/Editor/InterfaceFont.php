<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use GameEngine\EngineSettings;
use GL\VectorGraphics\VGContext;
use RuntimeException;

/** @internal Per-user editor font preference and NanoVG text rendering. */
final class InterfaceFont
{
    private string $choice = 'pixel';
    private readonly ?string $settingsPath;
    private ?VGContext $context = null;
    private int $face = -1;

    public function __construct()
    {
        $directory = EngineSettings::directory();
        $this->settingsPath = $directory === null ? null : $directory . '/interface.json';
        if ($this->settingsPath !== null && is_file($this->settingsPath)) {
            $settings = json_decode(@file_get_contents($this->settingsPath) ?: '', true);
            if (is_string($settings['font'] ?? null)) {
                $this->choice = $settings['font'];
            }
        }
    }

    public function choice(): string
    {
        return $this->choice;
    }

    public function apply(string $choice): void
    {
        if (!in_array($choice, ['pixel', 'system', 'mono'], true)) {
            $path = str_contains($choice, "\0") ? false : realpath($choice);
            if ($path === false || !is_file($path) || !is_readable($path)
                || !in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['ttf', 'otf'], true)) {
                throw new RuntimeException('Choose a readable TTF or OTF font file.');
            }
            $choice = $path;
        }
        $face = $this->context === null ? -1 : self::resolve($this->context, $choice);
        if ($choice !== 'pixel' && $face < 0) {
            throw new RuntimeException('Could not load this font. Choose another font.');
        }
        if ($this->settingsPath !== null) {
            $directory = dirname($this->settingsPath);
            $settings = json_encode(['font' => $choice], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ((!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory))
                || @file_put_contents($this->settingsPath, $settings . "\n", LOCK_EX) === false) {
                throw new RuntimeException('Could not save the editor font preference.');
            }
        }
        $this->choice = $choice;
        $this->face = $face;
    }

    public function attach(VGContext $context): void
    {
        if ($context !== $this->context) {
            $this->context = $context;
            $this->face = self::resolve($context, $this->choice);
        }
    }

    public function draw(VGContext $context, string $label, int $left, int $top, int $pixelSize, array $color): bool
    {
        if ($this->face < 0 || $context !== $this->context) {
            return false;
        }
        self::drawText($context, $this->face, $label, $left, $top, $pixelSize, $color);
        return true;
    }

    /** Draw within the width reserved by the pixel-font editor layout. */
    public static function drawText(VGContext $context, int $face, string $text, int $x, int $y, int $pixelSize, array $color): void
    {
        if ($text === '') {
            return;
        }
        $context->save();
        $context->fontFaceId($face);
        $context->fontSize(6.5 * $pixelSize);
        // NanoVG uses flags 1 and 64 for left and baseline alignment.
        $context->textAlign(1 | 64);
        $advance = $context->textBounds(0, 0, $text);
        $width = (strlen($text) * 4 - 0.5) * $pixelSize;
        $context->translate($x, $y + 4.5 * $pixelSize);
        if ($advance > $width) {
            $context->scale($width / $advance, 1);
        }
        $context->fillColori(...$color);
        $context->text(0, 0, $text);
        $context->restore();
    }

    public static function systemFace(VGContext $context, bool $monospace = false): int
    {
        $windowsFonts = (getenv('SystemRoot') ?: 'C:\\Windows') . '/Fonts/';
        $paths = $monospace ? [
            '/System/Library/Fonts/Supplemental/Andale Mono.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf',
            '/usr/share/fonts/truetype/liberation2/LiberationMono-Regular.ttf',
            '/usr/share/fonts/liberation-mono/LiberationMono-Regular.ttf',
            $windowsFonts . 'consola.ttf',
            $windowsFonts . 'cour.ttf',
        ] : [
            '/System/Library/Fonts/Supplemental/Arial.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/truetype/liberation2/LiberationSans-Regular.ttf',
            '/usr/share/fonts/liberation-sans/LiberationSans-Regular.ttf',
            '/usr/share/fonts/TTF/DejaVuSans.ttf',
            $windowsFonts . 'segoeui.ttf',
            $windowsFonts . 'arial.ttf',
        ];
        $name = $monospace ? 'editor-system-mono' : 'editor-system-sans';
        $existing = $context->findFont($name);
        if ($existing >= 0) {
            return $existing;
        }
        foreach ($paths as $path) {
            if (is_file($path) && ($face = $context->createFont($name, $path)) >= 0) {
                return $face;
            }
        }
        return -1;
    }

    private static function resolve(VGContext $context, string $choice): int
    {
        if ($choice === 'pixel') {
            return -1;
        }
        if ($choice === 'system' || $choice === 'mono') {
            return self::systemFace($context, monospace: $choice === 'mono');
        }
        if (!is_file($choice) || !is_readable($choice)) {
            return -1;
        }
        $name = 'editor-custom-' . hash('sha256', $choice);
        $existing = $context->findFont($name);
        return $existing >= 0 ? $existing : $context->createFont($name, $choice);
    }
}
