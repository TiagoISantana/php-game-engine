<?php

declare(strict_types=1);

use GameEngine\Editor\SceneEditor;
use GameEngine\Engine;
use GameEngine\Project\ExportOptions;
use GameEngine\Project\ExportPlatform;
use GameEngine\Project\Project;
use GameEngine\Project\ProjectBuild;
use GameEngine\Scene\GlobalLighting;
use GameEngine\Scene\Scene;
use GL\Math\Vec3;

ini_set('memory_limit', '-1');

require __DIR__ . '/vendor/autoload.php';

try {
    if (($argv[1] ?? null) === '--export') {
        if ($argc < 4 || $argc > 6) {
            fwrite(STDERR, "Usage: php main.php --export <project-folder> <destination> [macos|windows|linux] [php-runtime-folder]\n");
            exit(2);
        }
        $platform = isset($argv[4]) ? ExportPlatform::tryFrom(strtolower($argv[4])) : ExportPlatform::host();
        if ($platform === null || ($platform === ExportPlatform::MacOS && isset($argv[5]))) {
            throw new RuntimeException('Choose macos, windows, or linux. A portable runtime folder applies to Windows and Linux.');
        }
        $project = Project::open($argv[2]);
        $options = null;
        if (isset($argv[5])) {
            $saved = $project->exportOptions()[$platform->value] ?? new ExportOptions();
            $runtime = realpath($argv[5]) ?: throw new RuntimeException('The PHP runtime folder was not found.');
            $options = new ExportOptions($saved->name, $saved->iconPath, $runtime, $platform);
        }
        echo ProjectBuild::export($project, $argv[3], options: $options, platform: $platform), PHP_EOL;
        return;
    }

    $scene = new Scene();
    $scene->cameraPosition = new Vec3(7.2, 4.6, 9.6);
    $scene->cameraTarget = new Vec3(0.0, 1.85, 0.0);
    $scene->showGrid = true;
    $scene->lighting = new GlobalLighting();
    $editor = new SceneEditor($scene);
    $editor->addCube(recordHistory: false);

    if ($argc === 3 && $argv[1] === '--new') {
        $editor->createProject($argv[2]);
    } elseif ($argc === 2 && $argv[1] !== '--new') {
        $editor->openProject($argv[1]);
    } elseif ($argc !== 1) {
        fwrite(STDERR, "Usage: php main.php [project-folder] or php main.php --new <folder>\n");
        exit(2);
    }

    (new Engine())->run(
        $editor->renderScene(...),
        $editor->update(...),
        drawOverlay: $editor->draw(...),
        viewports: $editor->viewports(...),
        quitOnEscape: false,
        showFps: $editor->showFps(...),
        showProfiler: $editor->showProfiler(...),
        startMaximized: true,
        onWindowClose: $editor->requestExit(...),
        frameLimit: $editor->frameLimit(...),
        renderingBackend: $editor->renderingBackend(),
        showRendererStatus: true,
    );
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
