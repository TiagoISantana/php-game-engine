<?php

declare(strict_types=1);

namespace GameEngine\Editor;

/** @internal Actions in the editor's Project menu. */
enum ProjectAction: string
{
    case Create = 'New Project';
    case Open = 'Open Project';
    case Save = 'Save Project';
    case Export = 'Export Build';
    case InputMap = 'Input Map';
    case SetStartScene = 'Set Start Scene';
    case SetGameCamera = 'Set Game Camera';
    case EditGameScript = 'Edit game.php';
    case InstanceScene = 'Instance Scene';
    case InheritScene = 'Inherit Scene';
    case SetGravity = 'Scene Gravity';
    case AudioBuses = 'Audio Buses';
}
