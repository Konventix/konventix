<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\StaticServerUsage;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the "Game servers" list and the edit dialog's seed (spec B12).
 * The secrets are deliberately not here, only whether each is set: the RCON
 * and join passwords never reach the browser. `inUseBy` is the holder's
 * "Team A vs Team B", `inUseSessionId` links to its page.
 */
#[TypeScript]
final class StaticServerRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly string $name,
        public readonly ?string $gameId,
        public readonly ?string $gameName,
        public readonly string $host,
        public readonly int $port,
        public readonly ?int $tvPort,
        public readonly bool $isEnabled,
        public readonly ?string $notes,
        public readonly bool $rconPasswordSet,
        public readonly bool $serverPasswordSet,
        public readonly ?string $inUseSessionId,
        public readonly ?string $inUseBy,
    ) {}

    /**
     * From a row of `StaticServersQuery` (the joined attributes are read raw:
     * strict models throw on a missing attribute).
     *
     * @param  array<string, string>  $brandNames  brand ULID => name
     */
    public static function ofModel(StaticServer $server, array $brandNames): self
    {
        $attributes = $server->getAttributes();

        return new self(
            id: (string) $server->getKey(),
            brandId: $server->brand_id,
            brandName: $brandNames[$server->brand_id] ?? '—',
            name: $server->name,
            gameId: $server->game_id,
            gameName: isset($attributes['game_name']) ? (string) $attributes['game_name'] : null,
            host: $server->host,
            port: $server->port,
            tvPort: $server->tv_port,
            isEnabled: $server->is_enabled,
            notes: $server->notes,
            rconPasswordSet: $server->hasSecret('rcon_password'),
            serverPasswordSet: $server->hasSecret('server_password'),
            inUseSessionId: isset($attributes['in_use_session_id']) ? (string) $attributes['in_use_session_id'] : null,
            inUseBy: StaticServerUsage::label($attributes['in_use_sides'] ?? null),
        );
    }
}
