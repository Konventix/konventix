<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

/**
 * The engine a game runs on, which selects the match handler (D-GOP-06).
 * Typed rather than LanCore's `metadata['engine']`, which named a column
 * that did not exist and so never matched. A new engine is a new case and a
 * new driver behind `MatchHandler`.
 */
enum GameEngine: string
{
    case Cs2 = 'cs2';
}
