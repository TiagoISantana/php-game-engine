<?php

declare(strict_types=1);

namespace GameEngine\Project;

use RuntimeException;

/** @internal Relocates the current PHP CLI and its native dependencies into a macOS build. */
final class MacPhpRuntime
{
    /** @var array<string, string> Source Mach-O paths and their bundled filenames. */
    private array $files = [];
    /** @var array<string, true> */
    private array $names = [];
    private readonly string $architecture;
    private readonly string $phpDirectory;

    private function __construct(private readonly string $directory)
    {
        $this->architecture = php_uname('m');
        $this->phpDirectory = dirname(PHP_BINARY);
    }

    /** @return list<string> Modules to load explicitly beside the bundled PHP binary. */
    public static function install(string $directory): array
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            throw new RuntimeException('Export Build currently targets the macOS host.');
        }
        if (!extension_loaded('glfw')) {
            throw new RuntimeException('Start the exporter with PHP-GLFW loaded.');
        }
        if (!function_exists('proc_open')) {
            throw new RuntimeException('The exporter needs PHP process execution to relocate the macOS runtime.');
        }
        $runtime = new self($directory);
        $php = realpath(PHP_BINARY) ?: throw new RuntimeException('Could not locate the current PHP binary.');
        $phpCommands = $runtime->commands($php);
        $runtime->copyBinary($php, 'php', $phpCommands, []);

        $builtIn = explode("\n", BuildCommand::run([$php, '-n', '-r', 'echo implode("\\n", array_map("strtolower", get_loaded_extensions()));']));
        $modules = [];
        foreach (['glfw', 'ffi', 'zlib', 'phar'] as $module) {
            if (!extension_loaded($module) || in_array($module, $builtIn, true)) {
                continue;
            }
            $path = self::extensionFile($module);
            $modules[] = $runtime->copyBinary($path, $module . '.so', $runtime->commands($path), $phpCommands['rpaths']);
        }
        $runtime->check($modules);
        return $modules;
    }

    private static function extensionFile(string $module): string
    {
        $extensionDirectory = (string) ini_get('extension_dir');
        $configs = [php_ini_loaded_file(), ...explode(',', php_ini_scanned_files() ?: '')];
        foreach ($configs as $config) {
            if (!$config || ($source = @file_get_contents(trim($config))) === false) {
                continue;
            }
            preg_match_all('/^\s*extension\s*=\s*(?:"([^"]+)"|\x27([^\x27]+)\x27|([^;\r\n]+))/mi', $source, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $value = trim(($match[1] ?? '') ?: (($match[2] ?? '') ?: ($match[3] ?? '')));
                if (!in_array(strtolower(basename($value)), [$module, $module . '.so', 'php_' . $module . '.so'], true)) {
                    continue;
                }
                $path = AssetPath::absolute($value, $extensionDirectory);
                $resolved = realpath($path) ?: realpath($path . '.so');
                if ($resolved !== false && is_file($resolved)) {
                    return $resolved;
                }
            }
        }
        $path = realpath($extensionDirectory . '/' . $module . '.so');
        if ($path === false || !is_file($path)) {
            throw new RuntimeException('Could not locate the installed ' . $module . ' extension.');
        }
        return $path;
    }

    /** @return array{libraries: list<string>, rpaths: list<string>, id: ?string} */
    private function commands(string $file): array
    {
        $output = BuildCommand::run(['/usr/bin/otool', '-arch', $this->architecture, '-l', $file]);
        $libraries = $rpaths = [];
        $id = null;
        foreach (preg_split('/^Load command \d+\R/m', $output) as $command) {
            if (!preg_match('/^\s*cmd (LC_[A-Z_]+)$/m', $command, $kind)
                || !preg_match('/^\s*(?:name|path) (.+) \(offset \d+\)$/m', $command, $value)) {
                continue;
            }
            if ($kind[1] === 'LC_RPATH') {
                $rpaths[] = $this->expandLoaderPath($value[1], $file);
            } elseif ($kind[1] === 'LC_ID_DYLIB') {
                $id = $value[1];
            } elseif (in_array($kind[1], ['LC_LOAD_DYLIB', 'LC_LOAD_WEAK_DYLIB', 'LC_REEXPORT_DYLIB',
                'LC_LOAD_UPWARD_DYLIB', 'LC_LAZY_LOAD_DYLIB'], true)) {
                $libraries[] = $value[1];
            }
        }
        return ['libraries' => array_values(array_unique($libraries)), 'rpaths' => $rpaths, 'id' => $id];
    }

    /** @param array{libraries: list<string>, rpaths: list<string>, id: ?string} $commands @param list<string> $inheritedPaths */
    private function copyBinary(string $source, string $name, array $commands, array $inheritedPaths): string
    {
        if (isset($this->files[$source])) {
            return $this->files[$source];
        }
        if (isset($this->names[$name])) {
            $name = substr(hash('sha256', $source), 0, 10) . '-' . $name;
        }
        $this->files[$source] = $name;
        $this->names[$name] = true;
        $destination = $this->directory . '/' . $name;
        $architectures = preg_split('/\s+/', BuildCommand::run(['/usr/bin/lipo', '-archs', $source]));
        if (!in_array($this->architecture, $architectures, true)) {
            throw new RuntimeException(basename($source) . ' does not support ' . $this->architecture . '.');
        }
        if (count($architectures) > 1) {
            BuildCommand::run(['/usr/bin/lipo', $source, '-thin', $this->architecture, '-output', $destination]);
        } elseif (!@copy($source, $destination)) {
            throw new RuntimeException('Could not copy ' . basename($source) . '.');
        }
        if (!@chmod($destination, 0755)) {
            throw new RuntimeException('Could not make ' . $name . ' executable.');
        }

        $changes = [];
        if ($commands['id'] !== null) {
            array_push($changes, '-id', '@loader_path/' . $name);
        }
        $rpaths = array_values(array_unique([...$commands['rpaths'], ...$inheritedPaths]));
        foreach ($commands['libraries'] as $dependency) {
            if (self::systemLibrary($dependency)) {
                continue;
            }
            $path = $this->resolve($dependency, $source, $rpaths);
            if (self::systemLibrary($path)) {
                array_push($changes, '-change', $dependency, $path);
                continue;
            }
            $library = $this->files[$path] ?? $this->copyBinary($path, basename($path), $this->commands($path), $rpaths);
            array_push($changes, '-change', $dependency, '@loader_path/' . $library);
        }
        if ($changes !== []) {
            BuildCommand::run(['/usr/bin/install_name_tool', ...$changes, $destination]);
        }
        BuildCommand::run(['/usr/bin/codesign', '--force', '--sign', '-', $destination]);
        return $name;
    }

    /** @param list<string> $rpaths */
    private function resolve(string $dependency, string $source, array $rpaths): string
    {
        $candidates = str_starts_with($dependency, '@rpath/')
            ? array_map(static fn (string $path): string => $path . '/' . substr($dependency, 7), $rpaths)
            : [$this->expandLoaderPath($dependency, $source)];
        foreach ($candidates as $candidate) {
            if (self::systemLibrary($candidate)) {
                return $candidate;
            }
            if (($path = realpath($candidate)) !== false && is_file($path)) {
                return $path;
            }
        }
        throw new RuntimeException('Could not locate ' . $dependency . ' required by ' . basename($source) . '.');
    }

    private function expandLoaderPath(string $path, string $source): string
    {
        return match (true) {
            str_starts_with($path, '@loader_path/') => dirname($source) . substr($path, 12),
            str_starts_with($path, '@executable_path/') => $this->phpDirectory . substr($path, 16),
            default => $path,
        };
    }

    private static function systemLibrary(string $path): bool
    {
        return str_starts_with($path, '/usr/lib/') || str_starts_with($path, '/System/Library/');
    }

    /** @param list<string> $modules */
    private function check(array $modules): void
    {
        $arguments = self::arguments($this->directory, $modules);
        $output = BuildCommand::run([...$arguments, '-r', 'if (extension_loaded("glfw") && class_exists("GL\\Math\\Vec3")) echo "ready";']);
        if ($output !== 'ready') {
            throw new RuntimeException('The bundled PHP-GLFW runtime did not load.' . ($output === '' ? '' : ' ' . $output));
        }
    }

    /** @param list<string> $modules @return list<string> */
    public static function arguments(string $directory, array $modules): array
    {
        $arguments = [$directory . '/php', '-n', '-d', 'ffi.enable=1'];
        foreach ($modules as $module) {
            array_push($arguments, '-d', 'extension=' . $directory . '/' . $module);
        }
        return $arguments;
    }
}
