<?php

declare(strict_types=1);

namespace GameEngine\Editor;

/** @internal Placement relative to a Scene Tree row. */
enum TreeDropPosition
{
    case Before;
    case Child;
    case After;
}
