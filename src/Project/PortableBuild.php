<?php

declare(strict_types=1);

namespace GameEngine\Project;

use Phar;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/** @internal Packages the game and launcher around a supplied Windows or Linux runtime. */
final class PortableBuild
{
    /** @param array{compiler: string, windres: string, architecture: string}|null $windowsTools */
    public static function write(
        string $build,
        string $game,
        string $staging,
        ExportPlatform $platform,
        ?array $windowsTools,
        string $title,
        string $project,
        string $buildId,
        ?string $icon,
    ): void {
        $bin = $build . '/bin';
        $game = realpath($game) ?: throw new RuntimeException('Could not locate the staged game files.');
        $archive = new PharData($bin . '/game.zip', format: Phar::ZIP);
        $archive->buildFromDirectory($game);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($game, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST);
        foreach ($files as $file) {
            if ($file->isDir()) {
                $archive->addEmptyDir(AssetPath::forProject($file->getPathname(), $game));
            }
        }
        if (Phar::canCompress(Phar::GZ)) {
            $archive->compressFiles(Phar::GZ);
        }
        unset($archive);
        $metadata = json_encode(['platform' => $platform->value, 'title' => $title, 'project' => $project, 'id' => $buildId],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::writeFile($bin . '/build.json', $metadata . "\n");
        if ($icon !== null) {
            PortableAppIcon::install($icon, $bin . ($platform === ExportPlatform::Windows ? '/AppIcon.ico' : '/AppIcon.png'), $platform);
        }

        if ($windowsTools !== null) {
            self::writeWindowsLauncher($build . '/' . $title . '.exe', $staging, $windowsTools, $title,
                $icon === null ? null : $bin . '/AppIcon.ico');
            return;
        }
        self::writeFile($build . '/Play', <<<'SH'
            #!/bin/sh
            set -eu
            bundle=$(CDPATH= cd -P -- "$(dirname -- "$0")" && pwd -P)
            runtime="$bundle/bin/runtime"
            cd -- "$runtime"
            export LD_LIBRARY_PATH="$runtime:$runtime/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
            export PHP_INI_SCAN_DIR=
            if [ -f php.ini ]; then
                exec ./php -c php.ini -d ffi.enable=1 ../engine.phar "$@"
            fi
            exec ./php -n -d ffi.enable=1 ../engine.phar "$@"
            SH . "\n", executable: true);
        self::writeFile($build . '/Install Desktop Entry', <<<'SH'
            #!/bin/sh
            set -eu
            bundle=$(CDPATH= cd -P -- "$(dirname -- "$0")" && pwd -P)
            exec "$bundle/Play" --install-desktop
            SH . "\n", executable: true);
    }

    /** @return array{compiler: string, windres: string, architecture: string} */
    public static function windowsTools(string $architecture): array
    {
        $prefix = $architecture . '-w64-mingw32-';
        $directories = explode(PATH_SEPARATOR, getenv('PATH') ?: '');
        if (PHP_OS_FAMILY === 'Darwin') {
            // Finder and IDE launches may omit Homebrew from PATH.
            $directories[] = '/opt/homebrew/bin';
            $directories[] = '/usr/local/bin';
        }
        return [
            'compiler' => self::windowsTool($directories, $prefix, 'gcc'),
            'windres' => self::windowsTool($directories, $prefix, 'windres'),
            'architecture' => $architecture,
        ];
    }

    /** @param array{compiler: string, windres: string, architecture: string} $tools */
    private static function writeWindowsLauncher(string $destination, string $staging, array $tools, string $title, ?string $icon): void
    {
        $quotedTitle = self::resourceString($title);
        $iconEntry = $icon === null ? '' : '1 ICON ' . self::resourceString(str_replace('\\', '/', $icon));
        $source = $staging . '/launcher.rc';
        self::writeFile($source, <<<RC
            $iconEntry
            1 VERSIONINFO
            FILEVERSION 1,0,0,0
            PRODUCTVERSION 1,0,0,0
            FILEOS 0x40004L
            FILETYPE 1
            BEGIN
                BLOCK "StringFileInfo"
                BEGIN
                    BLOCK "040904b0"
                    BEGIN
                        VALUE "FileDescription", $quotedTitle
                        VALUE "ProductName", $quotedTitle
                    END
                END
                BLOCK "VarFileInfo"
                BEGIN
                    VALUE "Translation", 0x0409, 1200
                END
            END
            RC . "\n");
        $resource = $staging . '/launcher.o';
        BuildCommand::run([$tools['windres'], '--codepage=65001', '-i', $source, '-O', 'coff', '-o', $resource]);
        $bits = $tools['architecture'] === 'i686' ? '-m32' : '-m64';
        BuildCommand::run([$tools['compiler'], $bits, '-municode', '-mwindows', '-static', '-Os', '-s',
            __DIR__ . '/../../templates/windows-launcher.c', $resource, '-luser32', '-o', $destination]);
    }

    /** @param list<string> $directories */
    private static function windowsTool(array $directories, string $prefix, string $name): string
    {
        $suffix = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
        $programs = [$prefix . $name . $suffix];
        if (PHP_OS_FAMILY === 'Windows') {
            $programs[] = $name . $suffix;
        }
        foreach ($directories as $directory) {
            if (trim($directory, '"') === '') {
                continue;
            }
            foreach ($programs as $program) {
                $path = rtrim(trim($directory, '"'), '/\\') . DIRECTORY_SEPARATOR . $program;
                if (is_file($path) && is_executable($path)) {
                    return $path;
                }
            }
        }
        $hint = PHP_OS_FAMILY === 'Darwin' ? 'Run brew install mingw-w64, then retry.'
            : 'Add MinGW-w64 bin to PATH and restart the editor.';
        throw new RuntimeException($hint . ' Missing ' . $prefix . $name . '.');
    }

    private static function resourceString(string $value): string
    {
        return '"' . str_replace('"', '""', $value) . '"';
    }

    private static function writeFile(string $file, string $contents, bool $executable = false): void
    {
        if (@file_put_contents($file, $contents) !== strlen($contents)
            || ($executable && PHP_OS_FAMILY !== 'Windows' && !@chmod($file, 0755))) {
            throw new RuntimeException('Could not write ' . basename($file) . ' into the build.');
        }
    }
}
