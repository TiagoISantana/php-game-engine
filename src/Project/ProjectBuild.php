<?php

declare(strict_types=1);

namespace GameEngine\Project;

use FilesystemIterator;
use GameEngine\Audio\AudioBuses;
use GameEngine\Gameplay\InputMap;
use GameEngine\Rendering\Metal\MetalLibrary;
use GameEngine\Rendering\RenderingBackend;
use GameEngine\Scene\Scene;
use RuntimeException;
use UnexpectedValueException;

/** Creates a runnable copy of a project and the runtime it needs. */
final class ProjectBuild
{
    private const STAGING_PREFIX = '.php-game-build-';
    private const LAUNCHER = 'launch.sh';
    private const ENGINE = 'engine.phar';
    private const GAME = 'game.tar.gz';
    private const RUNTIME = 'php-runtime.tar.gz';

    /** @param array{scenes: list<array{name: string, scene: Scene}>, startScene: int, audioBuses: AudioBuses, inputMap: InputMap}|null $snapshot */
    public static function export(
        Project $project,
        string $destination,
        ?array $snapshot = null,
        ?ExportOptions $options = null,
        ?ExportPlatform $platform = null,
    ): string {
        $platform ??= ExportPlatform::host();
        $mac = $platform === ExportPlatform::MacOS;
        if ($mac && PHP_OS_FAMILY !== 'Darwin') {
            throw new RuntimeException('Build macOS apps from a Mac with PHP-GLFW and Xcode tools.');
        }
        $destination = rtrim($destination, PHP_OS_FAMILY === 'Windows' ? '/\\' : '/');
        if ($destination === '' || in_array(basename($destination), ['.', '..'], true)
            || (PHP_OS_FAMILY === 'Windows' && preg_match('/^[a-z]:$/i', $destination) === 1)) {
            throw new RuntimeException('Enter a path for the new build.');
        }
        if ($mac && strtolower(pathinfo($destination, PATHINFO_EXTENSION)) !== 'app') {
            $destination .= '.app';
        }
        $destination = AssetPath::absolute($destination, getcwd() ?: __DIR__);
        self::makeDirectory(dirname($destination));
        $parent = realpath(dirname($destination)) ?: throw new RuntimeException('Could not locate the build destination.');
        $destination = $parent . DIRECTORY_SEPARATOR . basename($destination);
        self::requireAvailable($destination);
        $snapshot ??= $project->read();
        $savedOptions = $project->exportOptions();
        $options ??= $savedOptions[$platform->value] ?? new ExportOptions();
        $title = $options->name ?? $project->name();
        $runtimeDirectory = null;
        $windowsTools = null;
        if (!$mac) {
            $platform->checkFileName($title);
            $platform->checkFileName($project->name());
            if ($options->runtimePath === null) {
                throw new RuntimeException('Choose a portable ' . $platform->label() . ' PHP runtime with PHP-GLFW.');
            }
            $runtimeDirectory = PortablePhpRuntime::directory(AssetPath::absolute($options->runtimePath, $project->directory), $platform);
            if ($runtimeDirectory === $project->directory) {
                throw new RuntimeException('Choose a separate folder for the PHP runtime.');
            }
            if ($platform === ExportPlatform::Windows) {
                $windowsTools = PortableBuild::windowsTools(PortablePhpRuntime::architecture($runtimeDirectory, $platform));
            }
        }
        $icon = $options->iconPath === null ? null : AssetPath::absolute($options->iconPath, $project->directory);
        $excludedRuntimes = $runtimeDirectory === null ? [] : [$runtimeDirectory];
        foreach ($savedOptions as $saved) {
            if ($saved->runtimePath !== null && ($directory = realpath($saved->runtimePath)) !== false) {
                $excludedRuntimes[] = $directory;
            }
        }
        $buildId = bin2hex(random_bytes(16));
        $staging = $parent . DIRECTORY_SEPARATOR . self::STAGING_PREFIX . $buildId;
        $build = $staging . ($mac ? '/Game.app' : '/Build');
        $bin = $build . ($mac ? '/Contents/Resources/bin' : '/bin');
        self::makeDirectory($staging);
        try {
            self::makeDirectory($bin);
            $files = $staging . '/files';
            self::writeProject($project, $files . '/game/' . $project->name(), $snapshot, $excludedRuntimes);
            $engine = __DIR__ . '/../..';
            $engineFiles = $staging . '/engine';
            foreach (['src', 'vendor', 'runtime.php', 'templates/game.php'] as $path) {
                self::copyTree($engine . '/' . $path, $engineFiles . '/' . $path);
            }
            if ($mac) {
                if ($icon !== null) {
                    MacAppIcon::install($icon, $bin . '/' . MacAppIcon::FILE_NAME, $staging);
                }
                $runtime = $files . '/runtime';
                self::makeDirectory($runtime);
                $modules = MacPhpRuntime::install($runtime);
                $php = MacPhpRuntime::arguments($runtime, $modules);
                if ($options->renderingBackend === RenderingBackend::Metal) {
                    BuildCommand::run([...$php, '-r', 'if (!class_exists(FFI::class)) { fwrite(STDERR, "Metal builds need PHP FFI.\n"); exit(1); }']);
                    MetalLibrary::build($bin . '/' . MetalLibrary::FILE_NAME);
                }
                self::packEngine($engineFiles, $bin . '/' . self::ENGINE, $php, 'runtime.php');
                self::packFiles($files, 'game', $bin . '/' . self::GAME);
                self::packFiles($files, 'runtime', $bin . '/' . self::RUNTIME);
                self::writeLauncher($bin, $buildId, $project->name(), $modules, $options);
                self::writeAppBundle($build, $title, $buildId, $icon !== null, $engine . '/templates/macos-launcher.m');
            } else {
                $runtime = $bin . '/runtime';
                self::copyTree($runtimeDirectory, $runtime, excludedDirectories: [realpath($staging)], minify: false);
                if ($platform === ExportPlatform::Windows) {
                    self::installWindowsOpenAl($runtime, $windowsTools['architecture']);
                    PortablePhpRuntime::enableWindowsFfi($runtime);
                } elseif (PHP_OS_FAMILY !== 'Windows' && !@chmod($runtime . '/php', 0755)) {
                    throw new RuntimeException('Could not make the Linux PHP binary executable.');
                }
                self::copyTree($engine . '/templates/portable-runtime.php', $engineFiles . '/templates/portable-runtime.php');
                self::packEngine($engineFiles, $bin . '/' . self::ENGINE, [PHP_BINARY], 'templates/portable-runtime.php');
                if ($platform === ExportPlatform::Windows) {
                    self::checkWindowsTree($files . '/game');
                    self::checkWindowsTree($runtime);
                }
                PortableBuild::write($build, $files . '/game', $staging, $platform, $windowsTools,
                    $title, $project->name(), $buildId, $icon);
            }

            self::requireAvailable($destination);
            if (!@rename($build, $destination)) {
                throw new RuntimeException('Could not publish the ' . $platform->label() . ' build.');
            }
        } finally {
            if (is_dir($staging)) {
                self::removeTree($staging);
            }
        }
        return $destination;
    }

    private static function installWindowsOpenAl(string $runtime, string $architecture): void
    {
        foreach (self::entries($runtime) as $entry) {
            if (strcasecmp($entry->getFilename(), 'OpenAL32.dll') === 0 && $entry->isFile()) {
                return;
            }
        }

        $source = __DIR__ . '/../../templates/windows-openal';
        self::copyTree($source . '/' . $architecture . '/OpenAL32.dll', $runtime . '/OpenAL32.dll', minify: false);
        self::copyTree($source . '/source', self::availablePath($runtime, 'OpenAL Soft 1.24.3'), minify: false);
    }

    public static function availablePath(string $parent, string $name, string $suffix = ''): string
    {
        $prefix = rtrim($parent, PHP_OS_FAMILY === 'Windows' ? '/\\' : '/') . DIRECTORY_SEPARATOR . $name;
        $path = $prefix . $suffix;
        for ($number = 2; ; ++$number) {
            clearstatcache(true, $path);
            if (!file_exists($path) && !is_link($path)) {
                return $path;
            }
            $path = $prefix . ' ' . $number . $suffix;
        }
    }

    /** @param list<string> $excludedRuntimes */
    private static function writeProject(Project $project, string $directory, array $snapshot, array $excludedRuntimes): void
    {
        self::makeDirectory($directory);
        $source = $project->directory;
        $assets = new ExportAssets($source);
        $assets->readManifest();
        $assets->scanFile($project->scriptPath());
        foreach (self::entries($source) as $entry) {
            if (!in_array($entry->getFilename(), ['project.json', Project::PLAYER_DATA_DIRECTORY, 'assets', ExportAssets::MANIFEST], true)) {
                self::copyTree($entry->getPathname(), $directory . '/' . $entry->getFilename(), [$source => true],
                    skipEditorFiles: true, excludedDirectories: $excludedRuntimes, skipMedia: true);
            }
        }

        $linked = null;
        $mapAsset = static function (string $path) use ($source, $directory, $assets, &$linked): string {
            $absolute = AssetPath::absolute($path, $source);
            $file = realpath($absolute);
            if ($file === false || !is_file($file)) {
                throw new RuntimeException('Missing project asset - ' . basename($path) . '.');
            }
            $assets->scanFile($absolute);
            $relative = $assets->relativePath($absolute) ?? $assets->relativePath($file);
            if ($relative !== null) {
                if (!is_file($directory . '/' . $relative)) {
                    self::copyTree($file, $directory . '/' . $relative);
                }
                return $relative;
            }
            $linked ??= self::availablePath($directory, 'Linked Assets');
            $destination = $linked . '/' . substr(hash('sha256', $file), 0, 16) . '/' . basename($absolute);
            if (!is_file($destination)) {
                self::copyTree($file, $destination);
            }
            return AssetPath::forProject($destination, $directory);
        };
        $mapScript = static function (string $source) use ($assets): string {
            $assets->scanScript($source);
            return PhpSource::minify($source);
        };
        $copy = Project::create($directory, $snapshot['scenes'], $snapshot['startScene'],
            $snapshot['audioBuses'], $snapshot['inputMap'], mapAsset: $mapAsset, mapScriptSource: $mapScript);
        foreach ($assets->files() as $relative => $file) {
            if (!is_file($directory . '/' . $relative)) {
                self::copyTree($file, $directory . '/' . $relative, [$source => true],
                    skipEditorFiles: true, excludedDirectories: $excludedRuntimes);
            }
        }
        if (!is_file($project->scriptPath()) && !@unlink($copy->scriptPath())) {
            throw new RuntimeException('Could not preserve the project frame script setting.');
        }
    }

    /** @param array<string, true> $ancestors @param list<string> $excludedDirectories */
    private static function copyTree(
        string $source,
        string $destination,
        array $ancestors = [],
        bool $skipEditorFiles = false,
        array $excludedDirectories = [],
        bool $minify = true,
        bool $skipMedia = false,
    ): void {
        $name = basename($source);
        if ($skipEditorFiles && (in_array($name, ['.git', '.idea', '.DS_Store'], true)
            || str_starts_with($name, self::STAGING_PREFIX) || str_starts_with($name, '.project-'))) {
            return;
        }
        if (is_dir($source)) {
            if ($skipEditorFiles && self::isBuildFolder($source)) {
                return;
            }
            $resolved = realpath($source);
            if ($resolved !== false && in_array($resolved, $excludedDirectories, true)) {
                return;
            }
            if ($resolved === false || isset($ancestors[$resolved])) {
                throw new RuntimeException('Could not copy the linked folder ' . $name . '.');
            }
            $ancestors[$resolved] = true;
            self::makeDirectory($destination);
            foreach (self::entries($source) as $entry) {
                self::copyTree($entry->getPathname(), $destination . '/' . $entry->getFilename(), $ancestors, $skipEditorFiles,
                    $excludedDirectories, $minify, $skipMedia);
            }
            return;
        }
        if ($skipMedia && ExportAssets::isMedia(strtolower(pathinfo($destination, PATHINFO_EXTENSION)))) {
            return;
        }
        self::makeDirectory(dirname($destination));
        if (!is_file($source) || !@copy($source, $destination)) {
            throw new RuntimeException('Could not copy ' . $name . ' into the build.');
        }
        if (!$minify && PHP_OS_FAMILY !== 'Windows' && is_executable($source)) {
            $permissions = @fileperms($source);
            if ($permissions === false || !@chmod($destination, $permissions & 0777)) {
                throw new RuntimeException('Could not preserve executable permissions for ' . $name . '.');
            }
        }
        if ($minify && ExportAssets::isPhp($destination)) {
            self::minifyFile($destination);
        }
    }

    private static function isBuildFolder(string $directory): bool
    {
        foreach ([$directory . '/Contents/Resources/bin/', $directory . '/bin/', $directory . '/'] as $bin) {
            if ((is_file($bin . self::LAUNCHER) || is_file($bin . 'Play.command')) && is_file($bin . self::ENGINE)
                && is_file($bin . self::GAME) && is_file($bin . self::RUNTIME)) {
                return true;
            }
            if (is_file($bin . 'build.json') && is_file($bin . self::ENGINE) && is_file($bin . 'game.zip')) {
                return true;
            }
        }
        return is_file($directory . '/Play.command') && is_file($directory . '/engine/runtime.php');
    }

    private static function checkWindowsTree(string $directory): void
    {
        $names = [];
        foreach (self::entries($directory) as $entry) {
            $name = $entry->getFilename();
            ExportPlatform::Windows->checkFileName($name);
            $key = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
            if (isset($names[$key])) {
                throw new RuntimeException('Two files in ' . $directory . ' have the same name on Windows.');
            }
            $names[$key] = true;
            if ($entry->isDir()) {
                self::checkWindowsTree($entry->getPathname());
            }
        }
    }

    private static function writeAppBundle(string $directory, string $appName, string $buildId, bool $hasIcon, string $launcher): void
    {
        $name = htmlspecialchars($appName, ENT_XML1 | ENT_DISALLOWED | ENT_SUBSTITUTE, 'UTF-8');
        $iconEntry = $hasIcon ? '<key>CFBundleIconFile</key><string>bin/' . MacAppIcon::FILE_NAME . '</string>' : '';
        $plist = <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
            <plist version="1.0">
            <dict>
                <key>CFBundleDisplayName</key>
                <string>$name</string>
                <key>CFBundleName</key>
                <string>$name</string>
                $iconEntry
                <key>CFBundleExecutable</key>
                <string>Play</string>
                <key>CFBundleIdentifier</key>
                <string>org.php-game-engine.game.$buildId</string>
                <key>CFBundlePackageType</key>
                <string>APPL</string>
                <key>CFBundleShortVersionString</key>
                <string>1.0</string>
                <key>CFBundleVersion</key>
                <string>1</string>
                <key>LSUIElement</key>
                <true/>
            </dict>
            </plist>
            XML;
        $contents = $directory . '/Contents';
        if (@file_put_contents($contents . '/Info.plist', $plist) !== strlen($plist)) {
            throw new RuntimeException('Could not write the macOS app information.');
        }
        self::makeDirectory($contents . '/MacOS');
        $architecture = php_uname('m');
        $minimum = $architecture === 'arm64' ? '11.0' : '10.13';
        BuildCommand::run(['/usr/bin/xcrun', '--sdk', 'macosx', 'clang', '-arch', $architecture,
            '-mmacosx-version-min=' . $minimum, '-fobjc-arc', '-framework', 'AppKit', $launcher, '-o', $contents . '/MacOS/Play']);
        BuildCommand::run(['/usr/bin/codesign', '--force', '--sign', '-', $directory]);
    }

    /** @param list<string> $php */
    private static function packEngine(string $source, string $destination, array $php, string $entry): void
    {
        $recipe = <<<'PHP'
            if (!class_exists(Phar::class)) {
                fwrite(STDERR, "PHP needs Phar to package the engine.\n");
                exit(1);
            }
            $archive = new Phar($argv[2]);
            $archive->startBuffering();
            $archive->buildFromDirectory($argv[1]);
            $archive->setSignatureAlgorithm(Phar::SHA256);
            $archive->setStub("<?php Phar::mapPhar(); require 'phar://' . __FILE__ . " . var_export('/' . $argv[3], true)
                . "; __HALT_COMPILER();");
            if (Phar::canCompress(Phar::GZ)) {
                $archive->compressFiles(Phar::GZ);
            }
            $archive->stopBuffering();
            PHP;
        BuildCommand::run([...$php, '-d', 'phar.readonly=0', '-r', $recipe, '--', $source, $destination, $entry]);
    }

    private static function packFiles(string $source, string $entry, string $destination): void
    {
        BuildCommand::run(['/usr/bin/tar', '--disable-copyfile', '-czf', $destination, '-C', $source, $entry]);
    }

    private static function minifyFile(string $path): void
    {
        $source = @file_get_contents($path);
        if ($source === false) {
            throw new RuntimeException('Could not read the build script ' . basename($path) . '.');
        }
        $minified = PhpSource::minify($source);
        if ($minified !== $source && @file_put_contents($path, $minified) !== strlen($minified)) {
            throw new RuntimeException('Could not write the minified build script ' . basename($path) . '.');
        }
    }

    private static function entries(string $directory): FilesystemIterator
    {
        try {
            return new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS);
        } catch (UnexpectedValueException $error) {
            throw new RuntimeException('Could not read folder ' . basename($directory) . '.', previous: $error);
        }
    }

    private static function requireAvailable(string $path): void
    {
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException('A build destination already exists at ' . $path . '.');
        }
    }

    private static function makeDirectory(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0777, true) && !is_dir($path)) {
            throw new RuntimeException('Could not create folder ' . $path . '.');
        }
    }

    private static function removeTree(string $directory): void
    {
        foreach (@scandir($directory) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $directory . '/' . $name;
            if (is_dir($path) && !is_link($path)) {
                self::removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($directory);
    }

    /** @param list<string> $modules */
    private static function writeLauncher(string $directory, string $buildId, string $projectName, array $modules, ExportOptions $options): void
    {
        $publish = <<<'PHP'
            if (!@rename($argv[1], $argv[2]) && !is_executable($argv[2] . '/runtime/php')) {
                fwrite(STDERR, "Could not prepare the game files.\n");
                exit(1);
            }
            PHP;
        $lines = [
            '#!/bin/sh',
            'set -eu',
            'bundle=$(CDPATH= cd -P -- "$(/usr/bin/dirname -- "$0")" && pwd -P)',
            'storage="${HOME:?}/Library/Application Support/PHP Game Engine/Builds"',
            'data="$storage/' . $buildId . '"',
            'name=' . self::shellQuote($projectName),
            'if [ ! -x "$data/runtime/php" ]; then',
            '    (',
            '        umask 077',
            '        /bin/mkdir -p -- "$storage"',
            '        stage=$(/usr/bin/mktemp -d "$storage/.unpack.XXXXXXXX")',
            '        trap ' . self::shellQuote('/bin/rm -rf -- "$stage"') . ' EXIT',
            "        trap 'exit 1' HUP INT TERM",
            '        /usr/bin/tar -xzf "$bundle/' . self::RUNTIME . '" -C "$stage"',
            '        /usr/bin/tar -xzf "$bundle/' . self::GAME . '" -C "$stage"',
            '        "$stage/runtime/php" -n -r ' . self::shellQuote($publish) . ' -- "$stage" "$data"',
            '    )',
            'fi',
            'project="$data/game/$name"',
            'cd -- "$project"',
            'set -- -n -d ffi.enable=1',
        ];
        foreach ($modules as $module) {
            $lines[] = 'set -- "$@" -d "extension=$data/runtime/' . $module . '"';
        }
        $windowTitle = $options->name === null ? '' : ' ' . self::shellQuote($options->name);
        $renderer = $options->renderingBackend === RenderingBackend::Metal ? ' --metal' : '';
        $lines[] = 'exec "$data/runtime/php" "$@" "$bundle/' . self::ENGINE . '" --exported' . $renderer . ' "$project"' . $windowTitle;
        $contents = implode("\n", $lines) . "\n";
        $path = $directory . '/' . self::LAUNCHER;
        if (@file_put_contents($path, $contents) !== strlen($contents) || !@chmod($path, 0755)) {
            throw new RuntimeException('Could not create the playable launcher.');
        }
    }

    private static function shellQuote(string $value): string
    {
        return "'" . str_replace("'", "'\"'\"'", $value) . "'";
    }
}
