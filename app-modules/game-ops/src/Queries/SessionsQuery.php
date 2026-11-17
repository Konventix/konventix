<?php

declare(strict_types=1);

namespace Konventix\GameOps\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The desk's session list (spec §11). Arguments: `[0]` the brands the
 * console user may see with GameOps on (`operatorBrandIds()`), `[1]` the
 * resolved filters — `brand`, `event`, `state`, `search`, and `match` (the
 * Competition match a desk badge links from, C4), each nullable.
 *
 * Runs on the admin host, where `BrandScope` hardens to zero rows
 * (ADR-0029): it escapes the scope and narrows to the given brands itself,
 * so an empty list reads nothing. Game and mode names come from a join and
 * the current server from correlated subqueries, so a page of sessions is
 * one round trip.
 *
 * @implements Query<MatchSession>
 */
final class SessionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewSessions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        /** @var array<string, string|null> $filters */
        $filters = $arguments[1] ?? [];

        $query = MatchSession::withoutBrandScope()
            ->select('game_ops_match_sessions.*')
            ->leftJoin('game_ops_games as games', 'games.id', '=', 'game_ops_match_sessions.game_id')
            ->leftJoin('game_ops_game_modes as modes', 'modes.id', '=', 'game_ops_match_sessions.game_mode_id')
            ->addSelect(['games.name as game_name', 'modes.name as mode_name'])
            ->addSelect([
                'deployment_provider' => $this->currentDeployment('provider'),
                'deployment_host' => $this->currentDeployment('host'),
                'deployment_port' => $this->currentDeployment('port'),
                'deployment_expires_at' => $this->currentDeployment('expires_at'),
            ])
            ->whereIn('game_ops_match_sessions.brand_id', $brandIds);

        if (($filters['brand'] ?? null) !== null) {
            $query->where('game_ops_match_sessions.brand_id', $filters['brand']);
        }

        if (($filters['event'] ?? null) !== null) {
            $query->where('game_ops_match_sessions.event_id', $filters['event']);
        }

        if (($filters['state'] ?? null) !== null) {
            $query->where('game_ops_match_sessions.state', $filters['state']);
        }

        if (($filters['match'] ?? null) !== null) {
            $query->where('game_ops_match_sessions.competition_match_id', $filters['match']);
        }

        if (($filters['search'] ?? null) !== null) {
            // Team names live in the `sides` snapshot (spec §4.4); escape
            // the LIKE wildcards so a search for "100%" means the text.
            $term = '%'.addcslashes((string) $filters['search'], '%_\\').'%';
            $query->whereRaw('game_ops_match_sessions.sides::text ilike ?', [$term]);
        }

        return $query;
    }

    /**
     * One column of the session's newest deployment that holds or awaits a
     * server — the same rule as `MatchSession::currentDeployment()`: not
     * terminal and not `releasing` (a server on its way back is no current
     * server).
     *
     * @return Builder<Deployment>
     */
    private function currentDeployment(string $column): Builder
    {
        $current = [DeploymentState::Requested, DeploymentState::Allocating, DeploymentState::Ready, DeploymentState::InUse];

        return Deployment::withoutBrandScope()
            ->select($column)
            ->whereColumn('game_ops_deployments.match_session_id', 'game_ops_match_sessions.id')
            ->whereIn('game_ops_deployments.state', array_map(static fn (DeploymentState $state): string => $state->value, $current))
            ->orderByDesc('game_ops_deployments.created_at')
            ->orderByDesc('game_ops_deployments.id')
            ->limit(1);
    }
}
