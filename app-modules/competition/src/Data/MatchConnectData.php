<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Models\MatchServer;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Where a match is played (GameOps spec §9.5, D-GOP-16): the address and,
 * when the server has one, the password. Built only for a member of a side
 * of the match — the hub card's rows are the viewer's own matches, the
 * match page asks `viewer.position` — so a spectator's payload never
 * carries it.
 */
#[TypeScript]
final class MatchConnectData extends Data
{
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly ?string $password,
    ) {}

    /**
     * Null when there is no server to connect to (none yet, or gone).
     */
    public static function ofServer(?MatchServer $server): ?self
    {
        if ($server === null || ! $server->connectable()) {
            return null;
        }

        $password = $server->server_password;

        return new self(
            host: (string) $server->connect_host,
            port: (int) $server->connect_port,
            password: is_string($password) && $password !== '' ? $password : null,
        );
    }
}
