<?php

declare(strict_types=1);

namespace Konventix\GameOps\Events;

/**
 * A player said something in a Minecraft server's chat (#760, D-GOP-21): the
 * sibling of `GameChatReceived` for a catalogue server assigned to a
 * competition (D-GOP-22), which Community turns into a line in that
 * competition's chat room. Carries message text, so it is on Telescope's
 * ignore list (`config/telescope.php`) and no listener logs it. Carries the
 * in-game name (at most 32) and nothing else about the player: no UUID, no
 * account. `lineId` is the plugin's random id for the line, with `serverId`
 * what makes a redelivery recognisable. Dispatched after commit.
 */
final readonly class MinecraftChatReceived
{
    public function __construct(
        public string $brandId,
        public string $competitionId,
        public string $serverId,
        public string $lineId,
        public string $playerName,
        public string $message,
        public string $saidAt,
    ) {}
}
