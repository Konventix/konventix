<?php

declare(strict_types=1);

namespace Konventix\GameOps\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Models\Deployment;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The running match servers of one event (first argument, an event ULID) that
 * have a spectator port (#760, D-GOP-19), with the match's raw `sides` as
 * `session_sides` for its "Team A vs Team B" label. Under the ambient brand
 * scope; the caller decides whether the viewer holds a ticket. Each row also
 * carries its game's setting as `game_client_version` (D-GOP-26).
 *
 * @implements Query<Deployment>
 */
final class EventMatchServersQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $eventId = (string) ($arguments[0] ?? '');

        return Deployment::query()
            ->select('game_ops_deployments.*')
            ->join('game_ops_match_sessions as played', 'played.id', '=', 'game_ops_deployments.match_session_id')
            ->addSelect('played.sides as session_sides')
            ->addSelect(['game_client_version' => DB::table('game_ops_games')
                ->select('client_version')
                ->whereColumn('game_ops_games.id', 'played.game_id')
                ->limit(1)])
            ->where('played.event_id', $eventId)
            ->whereIn('game_ops_deployments.state', [DeploymentState::Ready->value, DeploymentState::InUse->value])
            ->whereNotNull('game_ops_deployments.host')
            ->whereNotNull('game_ops_deployments.port')
            ->whereNotNull('game_ops_deployments.tv_port')
            ->orderBy('played.scheduled_at')
            ->orderBy('game_ops_deployments.id');
    }
}
