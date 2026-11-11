<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

/**
 * The engine a game runs on, which selects the match handler (D-GOP-06).
 * Typed rather than LanCore's `metadata['engine']`, which named a column
 * that did not exist and so never matched. A new engine is a new case and a
 * new driver behind `MatchHandler`.
 *
 * `Manual` is the engine without server control (D-GOP-28, e.g. Minecraft
 * Varo): no match handler, no session, no TMT2. Its competitions run with
 * results entered by hand.
 */
enum GameEngine: string
{
    case Cs2 = 'cs2';
    case Manual = 'manual';

    /**
     * Whether Konventix starts, configures and watches the game's matches on
     * a server. False means a match is played and its result entered by hand.
     */
    public function controlsServers(): bool
    {
        return $this !== self::Manual;
    }
}
