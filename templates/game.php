<?php

declare(strict_types=1);

use GameEngine\Gameplay\FirstPersonController;
use GameEngine\Input;
use GameEngine\Project\ProjectRuntime;

ini_set('memory_limit', '-1');

$controller = new FirstPersonController();

return static function (ProjectRuntime $game, Input $input, float $deltaTime) use ($controller): void {
    $controller->update($game->scene(), $input, $deltaTime);
};
