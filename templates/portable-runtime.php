<?php

declare(strict_types=1);

use GameEngine\Project\PortableGame;

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $data = PortableGame::open(dirname(Phar::running(false)), ($argv[1] ?? null) === '--install-desktop');
    if ($data === null) {
        return;
    }
    $argv = [$argv[0], '--exported', ...$data];
    $argc = count($argv);
    require dirname(__DIR__) . '/runtime.php';
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
