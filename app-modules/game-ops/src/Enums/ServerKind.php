<?php

declare(strict_types=1);

namespace Konventix\GameOps\Enums;

/**
 * What a catalogue server is (D-GOP-18, #760). It decides the join link, the
 * fields the form offers and how status is read (D-GOP-20): A2S for CS2,
 * Server List Ping for Minecraft Java. Minecraft servers are only registered
 * here, never started, stopped or configured by Konventix or Spawnpoint.
 */
enum ServerKind: string
{
    case Cs2 = 'cs2';
    case MinecraftJava = 'minecraft_java';

    public const int MINECRAFT_DEFAULT_PORT = 25565;

    public const int MINECRAFT_DEFAULT_RCON_PORT = 25575;

    /** Whether the kind has a spectator (TV) port and a join password. */
    public function hasTvAndPassword(): bool
    {
        return $this === self::Cs2;
    }
}
