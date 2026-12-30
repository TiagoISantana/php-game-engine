<?php

declare(strict_types=1);

use GameEngine\Engine;
use GameEngine\EngineSettings;
use GameEngine\Input;
use GameEngine\Project\Project;
use GameEngine\Project\ProjectRuntime;
use GameEngine\Rendering\RenderingBackend;

require_once __DIR__ . '/vendor/autoload.php';

$arguments = array_slice($argv, 1);
$exported = ($arguments[0] ?? null) === '--exported';
$renderer = RenderingBackend::OpenGL;
if ($exported) {
    array_shift($arguments);
    if (($arguments[0] ?? null) === '--metal') {
        array_shift($arguments);
        $renderer = RenderingBackend::Metal;
    }
}
if (count($arguments) < 1 || count($arguments) > 2) {
    fwrite(STDERR, "Usage: php runtime.php <project-folder> [window-title]\n");
    exit(2);
}

try {
    $settings = $exported ? null : new EngineSettings();
    $project = Project::open($arguments[0]);
    ['scenes' => $scenes, 'startScene' => $startScene] = $project->read();
    $runtime = new ProjectRuntime($scenes, $startScene, $project);
    try {
        $update = static function (Input $input, float $deltaTime) use ($runtime): void {
            $runtime->update($input, $deltaTime);
            if ($runtime->quitRequested()) {
                $input->requestClose();
            }
        };
        (new Engine())->run($runtime->scene(...), $update, $arguments[1] ?? $project->name(), drawOverlay: $runtime->drawUi(...),
            showFps: static fn (): bool => !$exported && !$runtime->hasVisibleOverlay(), startFullscreen: $exported, enableProfiler: !$exported,
            frameLimit: $settings?->frameLimit() ?? EngineSettings::DEFAULT_FRAME_LIMIT,
            renderingBackend: $settings?->renderingBackend() ?? $renderer);
    } finally {
        $runtime->closeAudio();
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
