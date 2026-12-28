<?php

declare(strict_types=1);

use GameEngine\Gameplay\FirstPersonController;
use GameEngine\Input;
use GameEngine\Project\ProjectRuntime;

$controller = new FirstPersonController();

return static function (ProjectRuntime $game, Input $input, float $deltaTime) use ($controller): void {
    $controller->update($game->scene(), $input, $deltaTime);
};
