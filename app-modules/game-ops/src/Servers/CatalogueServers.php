<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Illuminate\Database\Eloquent\Builder;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\StaticServer;

/**
 * Which catalogue servers a match may run on and what is copied from one
 * onto its deployment. One place for the two ways a catalogue server reaches
 * a match: the desk's pick (`AttachManualServer`) and the mode's own
 * provisioning (`CatalogueServerProvider`, A5 #783), so they cannot drift.
 */
final class CatalogueServers
{
    /**
     * The brand's enabled catalogue servers of the engine's server kind that
     * are not fun servers (D-GOP-27) and are for the match's game or any
     * game. Not a check of the secrets or of who holds the server.
     *
     * @return Builder<StaticServer>
     */
    public static function offered(MatchSession $session): Builder
    {
        return StaticServer::withoutBrandScope()
            ->where('game_ops_static_servers.brand_id', $session->brand_id)
            ->where('game_ops_static_servers.is_enabled', true)
            ->where('game_ops_static_servers.kind', $session->engine->definition()->serverKind->value ?? '')
            ->where('game_ops_static_servers.is_fun_server', false)
            ->where(fn (Builder $inner) => $inner
                ->whereNull('game_ops_static_servers.game_id')
                ->orWhere('game_ops_static_servers.game_id', $session->game_id));
    }

    /**
     * Whether a server may be picked for the match at all (the desk's pick
     * of one it names).
     */
    public static function isOffered(StaticServer $server, MatchSession $session): bool
    {
        $kind = $session->engine->definition()->serverKind;

        return $server->brand_id === $session->brand_id
            && $server->is_enabled
            && $kind !== null
            && $server->kind === $kind
            && ! $server->is_fun_server
            && ($server->game_id === null || $server->game_id === $session->game_id);
    }

    /**
     * The address and secrets as they go onto a deployment, copied
     * server-side: the browser never holds a password.
     *
     * @return array{host: string, port: int, tv_port: int|null, manual_secrets: array<string, string|null>, static_server_id: string}
     */
    public static function endpoint(StaticServer $server): array
    {
        return [
            'host' => $server->host,
            'port' => $server->port,
            'tv_port' => $server->tv_port,
            'manual_secrets' => [
                'rcon_password' => $server->secret('rcon_password'),
                'server_password' => $server->secret('server_password'),
            ],
            'static_server_id' => (string) $server->getKey(),
        ];
    }
}
