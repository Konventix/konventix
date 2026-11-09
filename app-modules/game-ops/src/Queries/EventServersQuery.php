<?php

declare(strict_types=1);

namespace Konventix\GameOps\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The catalogue servers a player of one event may be shown (#760, D-GOP-19):
 * enabled, switched visible, and assigned to the event (first argument, an
 * event ULID), under the ambient brand scope. Whether the viewer holds a
 * ticket for that event is the caller's judgement (`Servers\EventServersPage`):
 * the rows hold secrets, so nothing may map one out for somebody without it.
 * Each row carries its game's setting as the raw `game_client_version`
 * (D-GOP-26), which `StaticServer::clientVersion()` folds in.
 *
 * @implements Query<StaticServer>
 */
final class EventServersQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $eventId = (string) ($arguments[0] ?? '');

        return StaticServer::query()
            ->select('game_ops_static_servers.*')
            ->addSelect(['game_client_version' => DB::table('game_ops_games')
                ->select('client_version')
                ->whereColumn('game_ops_games.id', 'game_ops_static_servers.game_id')
                ->limit(1)])
            ->where('is_enabled', true)
            ->where('is_visible', true)
            ->whereIn('id', DB::table('game_ops_static_server_events')->where('event_id', $eventId)->select('static_server_id'))
            ->orderBy('name')
            ->orderBy('id');
    }
}
