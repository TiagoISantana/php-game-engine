<?php

declare(strict_types=1);

namespace GameEngine\Project;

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
    ) {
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
        foreach ([$name, $icon, $runtime] as $value) {
            if ($value !== null && !is_string($value)) {
                throw new RuntimeException('Invalid ' . $platform->label() . ' export options.');
            }
        }
        return new self($name, $icon === null ? null : AssetPath::absolute($icon, $directory),
            $runtime === null ? null : AssetPath::absolute($runtime, $directory), $platform);
    }

    /** @return array{name?: string, icon?: string, runtime?: string} */
    public function definition(string $directory): array
    {
        $record = $this->name === null ? [] : ['name' => $this->name];
        foreach (['icon' => $this->iconPath, 'runtime' => $this->runtimePath] as $key => $path) {
            if ($path !== null) {
                $record[$key] = AssetPath::forProject(AssetPath::absolute($path, $directory), $directory);
            }
        }
        return $record;
    }
}
