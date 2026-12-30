<?php

declare(strict_types=1);

namespace GameEngine;

use GameEngine\Project\ExportPlatform;
use GameEngine\Rendering\RenderingBackend;
use RuntimeException;

/** Local engine preferences shared across projects. */
final class EngineSettings
{
    public const DEFAULT_FRAME_LIMIT = 60;
    public const FRAME_LIMITS = [self::DEFAULT_FRAME_LIMIT, 120, 144, 0];

    private readonly ?string $path;
    private int $frameLimit = self::DEFAULT_FRAME_LIMIT;
    private RenderingBackend $renderer = RenderingBackend::OpenGL;
    private ExportPlatform $exportPlatform;

    public function __construct()
    {
        $this->exportPlatform = ExportPlatform::host();
        $directory = self::directory();
        $this->path = $directory === null ? null : $directory . '/engine.json';
        if ($this->path !== null && is_file($this->path)) {
            $settings = self::read($this->path);
            $limit = $settings['frameLimit'] ?? null;
            if (in_array($limit, self::FRAME_LIMITS, true)) {
                $this->frameLimit = $limit;
            }
            if (PHP_OS_FAMILY === 'Darwin' && ($settings['renderer'] ?? null) === RenderingBackend::Metal->value) {
                $this->renderer = RenderingBackend::Metal;
            }
            $platform = $settings['exportPlatform'] ?? null;
            if (is_string($platform)) {
                $this->exportPlatform = ExportPlatform::tryFrom($platform) ?? $this->exportPlatform;
            }
        }
    }

    public static function directory(): ?string
    {
        $config = getenv('XDG_CONFIG_HOME') ?: match (PHP_OS_FAMILY) {
            'Windows' => getenv('APPDATA') ?: null,
            'Darwin' => ($home = getenv('HOME')) ? $home . '/Library/Application Support' : null,
            default => ($home = getenv('HOME')) ? $home . '/.config' : null,
        };
        return $config === null ? null : rtrim($config, '/\\') . '/php-game-engine';
    }

    public function frameLimit(): int
    {
        return $this->frameLimit;
    }

    public function setFrameLimit(int $limit): void
    {
        if (!in_array($limit, self::FRAME_LIMITS, true)) {
            throw new RuntimeException('Choose 60 FPS, 120 FPS, 144 FPS, or Uncapped.');
        }
        $this->save(['frameLimit' => $limit]);
        $this->frameLimit = $limit;
    }

    public function renderingBackend(): RenderingBackend
    {
        return $this->renderer;
    }

    public function setRenderingBackend(RenderingBackend $renderer): void
    {
        if ($renderer === RenderingBackend::Metal && PHP_OS_FAMILY !== 'Darwin') {
            throw new RuntimeException('Metal is available on macOS.');
        }
        $this->save(['renderer' => $renderer->value]);
        $this->renderer = $renderer;
    }

    public function exportPlatform(): ExportPlatform
    {
        return $this->exportPlatform;
    }

    public function setExportPlatform(ExportPlatform $platform): void
    {
        $this->save(['exportPlatform' => $platform->value]);
        $this->exportPlatform = $platform;
    }

    private static function read(string $path): array
    {
        $settings = json_decode(@file_get_contents($path) ?: '', true);
        return is_array($settings) ? $settings : [];
    }

    private function save(array $changes): void
    {
        if ($this->path === null) {
            return;
        }
        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the engine settings folder.');
        }
        $lock = @fopen($this->path . '.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Could not save engine settings.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Could not lock engine settings.');
            }
            $temporary = @tempnam($directory, '.engine-');
            if ($temporary === false) {
                throw new RuntimeException('Could not save engine settings.');
            }
            try {
                $settings = json_encode(array_replace(self::read($this->path), $changes), JSON_THROW_ON_ERROR) . "\n";
                if (realpath(dirname($temporary)) !== realpath($directory)
                    || @file_put_contents($temporary, $settings) !== strlen($settings)
                    || !@rename($temporary, $this->path)) {
                    throw new RuntimeException('Could not save engine settings.');
                }
            } finally {
                @unlink($temporary);
            }
        } finally {
            fclose($lock);
        }
    }
}
