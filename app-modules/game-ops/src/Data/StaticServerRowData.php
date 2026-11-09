<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Enums\ClientVersionMode;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\StaticServerUsage;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the "Game servers" list and the edit dialog's seed (spec B12).
 * The secrets are deliberately not here, only whether each is set: the RCON
 * and join passwords never reach the browser. `inUseBy` is the holder's
 * "Team A vs Team B", `inUseSessionId` links to its page. `kind`, `rconPort`,
 * `isVisible`, `competitionId` and `eventIds` are the #760 additions (the
 * assignments are the pivot's event ULIDs; `chatTokenSet` and `chatLastLineAt`
 * are the Minecraft chat plugin's token (whether it exists, never the token)
 * and the last line it delivered); `clientVersionMode` and `clientVersion`
 * are the server's own override (D-GOP-26), `effectiveClientVersion` what
 * players need after the game's setting is applied (null is latest) and
 * `versionMismatch` whether a Minecraft server reports another version than
 * a specific one; `isFunServer` is the CS2 "Server chat (fun server)" switch
 * (D-GOP-27) and `chatLogRegisteredAt` when Konventix last saw its HTTP log
 * address on the server (the log secret itself never leaves GameOps); `status` is the last probe's
 * answer and stays null until the status slice fills it.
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
        public readonly ServerKind $kind = ServerKind::Cs2,
        public readonly ?int $rconPort = null,
        public readonly bool $isVisible = false,
        public readonly ?string $competitionId = null,
        /** @var list<string> */
        public readonly array $eventIds = [],
        public readonly ?ServerStatusData $status = null,
        public readonly bool $chatTokenSet = false,
        public readonly ?string $chatLastLineAt = null,
        public readonly ClientVersionMode $clientVersionMode = ClientVersionMode::Game,
        public readonly ?string $clientVersion = null,
        public readonly ?string $effectiveClientVersion = null,
        public readonly bool $versionMismatch = false,
        public readonly bool $isFunServer = false,
        public readonly ?string $chatLogRegisteredAt = null,
    ) {}

    /**
     * From a row of `StaticServersQuery` (the joined attributes are read raw:
     * strict models throw on a missing attribute).
     *
     * @param  array<string, string>  $brandNames  brand ULID => name
     */
    public static function ofModel(StaticServer $server, array $brandNames, ?ServerStatusData $status = null): self
    {
        $attributes = $server->getAttributes();
        $gameVersion = isset($attributes['game_client_version']) ? (string) $attributes['game_client_version'] : null;
        $effective = $server->clientVersion($gameVersion);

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
            rconPasswordSet: $server->has_rcon_password,
            serverPasswordSet: $server->has_server_password,
            inUseSessionId: isset($attributes['in_use_session_id']) ? (string) $attributes['in_use_session_id'] : null,
            inUseBy: StaticServerUsage::label($attributes['in_use_sides'] ?? null),
            kind: $server->kind,
            rconPort: $server->rcon_port,
            isVisible: $server->is_visible,
            competitionId: $server->competition_id,
            eventIds: StaticServerUsage::eventIds($attributes['event_ids'] ?? null),
            status: $status,
            chatTokenSet: $server->chat_token_hash !== null,
            chatLastLineAt: $server->chat_last_line_at?->toIso8601String(),
            clientVersionMode: $server->client_version_mode,
            clientVersion: $server->client_version,
            effectiveClientVersion: $effective->specific(),
            versionMismatch: $effective->mismatches($server->kind, $status?->online === true ? $status->version : null),
            isFunServer: $server->is_fun_server,
            chatLogRegisteredAt: $server->chat_log_registered_at?->toIso8601String(),
        );
    }
}
