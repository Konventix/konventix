<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers\Rcon;

use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\StaticServer;

/**
 * Says one already-sanitised line to everybody on a Minecraft server:
 * `tellraw @a {"text":"..."}`. The text goes through `json_encode`, so a quote
 * or a backslash can only ever be text, whatever the sanitiser let through.
 * Needs the RCON port and password of the server's settings: a server
 * without either, or of another kind, is `false` without a call.
 */
final class MinecraftRcon
{
    public function __construct(private readonly RconClient $client) {}

    /**
     * @return bool whether the server took the command
     */
    public function say(StaticServer $server, string $line): bool
    {
        $password = $server->secret('rcon_password');

        if ($server->kind !== ServerKind::MinecraftJava || $server->rcon_port === null || $password === null) {
            return false;
        }

        $json = json_encode(['text' => $line], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        try {
            $this->client->run($server->host, $server->rcon_port, $password, 'tellraw @a '.$json);
        } catch (RconFailed) {
            return false;
        }

        return true;
    }
}
