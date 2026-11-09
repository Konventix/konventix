<?php

declare(strict_types=1);

namespace Konventix\GameOps\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\StaticServerUsage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The desk picker's servers (spec B12): the enabled catalogue servers of one
 * brand (first argument, a brand ULID) for one game (second argument, a game
 * ULID) plus the any-game ones, each with the match that holds it. Behind
 * `operate-sessions`, not `manage-servers`: a desk that may attach a manual
 * server may pick from the catalogue. Only CS2 servers: a match is never
 * played on a Minecraft entry (#760), nor on a fun server (D-GOP-27). The brand is the session's own, which
 * the controller has already held to the console scope. The secrets are never
 * part of what a caller maps out of a row.
 *
 * @implements Query<StaticServer>
 */
final class StaticServerOptionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brandId = (string) ($arguments[0] ?? '');
        $gameId = (string) ($arguments[1] ?? '');

        return StaticServerUsage::join(StaticServer::withoutBrandScope())
            ->where('game_ops_static_servers.brand_id', $brandId)
            ->where('game_ops_static_servers.is_enabled', true)
            ->where('game_ops_static_servers.kind', ServerKind::Cs2->value)
            ->where('game_ops_static_servers.is_fun_server', false)
            ->where(fn (Builder $inner) => $inner
                ->whereNull('game_ops_static_servers.game_id')
                ->orWhere('game_ops_static_servers.game_id', $gameId))
            ->orderBy('game_ops_static_servers.name')
            ->orderBy('game_ops_static_servers.id');
    }
}
