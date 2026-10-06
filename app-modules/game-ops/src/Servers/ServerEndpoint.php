<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

/**
 * Where players and the handler reach a server: the game/RCON port and the
 * optional CSTV port.
 */
final readonly class ServerEndpoint
{
    public function __construct(
        public string $host,
        public int $port,
        public ?int $tvPort,
    ) {}
}
