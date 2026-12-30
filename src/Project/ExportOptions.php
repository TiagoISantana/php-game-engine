<?php

declare(strict_types=1);

namespace GameEngine\Project;

use GameEngine\Rendering\RenderingBackend;
use RuntimeException;

/** Branding and the portable PHP runtime selected for one build target. */
final class ExportOptions
{
    public readonly ?string $name;

    public function __construct(
        ?string $name = null,
        public readonly ?string $iconPath = null,
        public readonly ?string $runtimePath = null,
        ExportPlatform $platform = ExportPlatform::MacOS,
        public readonly RenderingBackend $renderingBackend = RenderingBackend::OpenGL,
    ) {
        if ($renderingBackend === RenderingBackend::Metal && $platform !== ExportPlatform::MacOS) {
            throw new RuntimeException('Metal is available for macOS builds.');
        }
        $name = trim($name ?? '');
        if ($name === '') {
            $this->name = null;
            return;
        }
        $suffix = match ($platform) {
            ExportPlatform::MacOS => '.app',
            ExportPlatform::Windows => '.exe',
            ExportPlatform::Linux => '',
        };
        if ($suffix !== '' && str_ends_with(strtolower($name), $suffix)) {
            $name = rtrim(substr($name, 0, -strlen($suffix)));
        }
        $platform->checkFileName($name);
        $this->name = $name;
    }

    public static function fromRecord(array $record, string $directory, ExportPlatform $platform = ExportPlatform::MacOS): self
    {
        $name = $record['name'] ?? null;
        $icon = $record['icon'] ?? null;
        $runtime = $record['runtime'] ?? null;
        $renderer = $record['renderer'] ?? RenderingBackend::OpenGL->value;
        foreach ([$name, $icon, $runtime] as $value) {
            if ($value !== null && !is_string($value)) {
                throw new RuntimeException('Invalid ' . $platform->label() . ' export options.');
            }
        }
        if (!is_string($renderer) || ($backend = RenderingBackend::tryFrom($renderer)) === null) {
            throw new RuntimeException('Invalid rendering backend for ' . $platform->label() . ' export.');
        }
        return new self($name, $icon === null ? null : AssetPath::absolute($icon, $directory),
            $runtime === null ? null : AssetPath::absolute($runtime, $directory), $platform, $backend);
    }

    /** @return array{name?: string, icon?: string, runtime?: string, renderer?: string} */
    public function definition(string $directory): array
    {
        $record = $this->name === null ? [] : ['name' => $this->name];
        foreach (['icon' => $this->iconPath, 'runtime' => $this->runtimePath] as $key => $path) {
            if ($path !== null) {
                $record[$key] = AssetPath::forProject(AssetPath::absolute($path, $directory), $directory);
            }
        }
        if ($this->renderingBackend !== RenderingBackend::OpenGL) {
            $record['renderer'] = $this->renderingBackend->value;
        }
        return $record;
    }
}
