<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\StaticServer;

/**
 * What "a catalogue server is in use" means (spec B12): it holds a
 * deployment that is not terminal. At most one such deployment exists per
 * server (the partial unique index `game_ops_deployments_static_server_busy`),
 * so the joins below never multiply a row.
 */
final class StaticServerUsage
{
    /**
     * The deployment states that give a server back, as strings.
     *
     * @return list<string>
     */
    public static function freeStates(): array
    {
        return array_values(array_map(
            static fn (DeploymentState $state): string => $state->value,
            array_filter(DeploymentState::cases(), static fn (DeploymentState $state): bool => $state->isTerminal()),
        ));
    }

    /**
     * The servers query with the game's name and the holder joined on:
     * `game_name`, `game_client_version`, `in_use_session_id` and `in_use_sides` (the holder's raw
     * sides JSON, which `label()` reads) and `event_ids` (the assigned
     * events as a JSON list, which `eventIds()` reads) are raw attributes of
     * every row.
     *
     * @param  Builder<StaticServer>  $query
     * @return Builder<StaticServer>
     */
    public static function join(Builder $query): Builder
    {
        return $query
            ->select('game_ops_static_servers.*')
            ->leftJoin('game_ops_deployments as busy', function (JoinClause $join): void {
                $join->on('busy.static_server_id', '=', 'game_ops_static_servers.id')
                    ->whereNotIn('busy.state', self::freeStates());
            })
            ->leftJoin('game_ops_match_sessions as busy_session', 'busy_session.id', '=', 'busy.match_session_id')
            ->leftJoin('game_ops_games as server_games', 'server_games.id', '=', 'game_ops_static_servers.game_id')
            ->addSelect([
                'busy.match_session_id as in_use_session_id',
                'busy_session.sides as in_use_sides',
                'server_games.name as game_name',
                'server_games.client_version as game_client_version',
            ])
            ->selectRaw('(select coalesce(json_agg(assigned.event_id order by assigned.event_id), \'[]\'::json) from game_ops_static_server_events as assigned where assigned.static_server_id = game_ops_static_servers.id) as event_ids');
    }

    /**
     * The `event_ids` a joined row carries: a JSON list of event ULIDs, or
     * nothing.
     *
     * @return list<string>
     */
    public static function eventIds(mixed $raw): array
    {
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }

    /**
     * "Team A vs Team B" from a session's sides (the array, or the JSON text
     * a join returns); null when there is nothing to name.
     */
    public static function label(mixed $sides): ?string
    {
        $decoded = is_string($sides) ? json_decode($sides, true) : $sides;

        if (! is_array($decoded)) {
            return null;
        }

        return implode(' vs ', array_map(
            static fn (mixed $side): string => is_array($side) ? (string) ($side['name'] ?? '') : '',
            $decoded,
        ));
    }

    /**
     * The non-terminal deployment holding the server, other than the given
     * session's own. The row lock on the server (taken by the callers)
     * makes the answer final for the caller's transaction.
     */
    public static function busyDeployment(string $staticServerId, ?string $exceptSessionId = null): ?Deployment
    {
        return Deployment::withoutBrandScope()
            ->where('static_server_id', $staticServerId)
            ->whereNotIn('state', self::freeStates())
            ->when($exceptSessionId !== null, static fn (Builder $query) => $query->where('match_session_id', '!=', $exceptSessionId))
            ->first();
    }
}
