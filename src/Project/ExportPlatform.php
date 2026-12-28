<?php

declare(strict_types=1);

namespace GameEngine\Project;

use RuntimeException;

enum ExportPlatform: string
{
    case MacOS = 'macos';
    case Windows = 'windows';
    case Linux = 'linux';

    public static function host(): self
    {
        return match (PHP_OS_FAMILY) {
            'Windows' => self::Windows,
            'Linux' => self::Linux,
            default => self::MacOS,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::MacOS => 'macOS',
            self::Windows => 'Windows',
            self::Linux => 'Linux',
        };
    }

    public function recordKey(): string
    {
        return $this === self::MacOS ? 'macExport' : $this->value . 'Export';
    }

    public function checkFileName(string $name): void
    {
        $invalid = $name === '' || in_array($name, ['.', '..'], true) || preg_match('~[/\p{Cc}]~u', $name) !== 0;
        if ($this === self::Windows) {
            $invalid = $invalid || strpbrk($name, '<>:"\\|?*') !== false || rtrim($name, ' .') !== $name
                || preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³])(?:\.|$)/iu', $name) === 1;
        } elseif ($this === self::MacOS) {
            $invalid = $invalid || str_contains($name, ':');
        }
        if ($invalid) {
            throw new RuntimeException('Choose a ' . $this->label() . ' compatible name for ' . ($name === '' ? 'the app' : $name) . '.');
        }
    }
}
