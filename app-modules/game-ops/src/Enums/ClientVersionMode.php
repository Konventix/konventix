<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

/**
 * How a catalogue server picks the client version players need (D-GOP-26,
 * #760): like its game's setting (the default, and what every server that
 * existed before means), "latest" whatever the game says, or a specific
 * version of its own.
 */
enum ClientVersionMode: string
{
    case Game = 'game';
    case Latest = 'latest';
    case Specific = 'specific';
}
