<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers\Rcon;

/**
 * Runs one command on a game server over RCON and returns its answer. The
 * seam tests swap for a fake (`MinecraftRcon` is the only caller).
 */
interface RconClient
{
    /**
     * @throws RconFailed
     */
    public function run(string $host, int $port, string $password, string $command): string;
}
