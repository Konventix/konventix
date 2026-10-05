<?php

declare(strict_types=1);

namespace Konventix\GameOps\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * One session for the desk's session page and its actions. Argument `[0]`:
 * every brand the console scope lets this user see — **not** narrowed to
 * brands with GameOps on, so the controller can tell "module off for a
 * brand you can see" (#420's page) from "not yours" (404). Deployments are
 * eager-loaded newest first; the game and mode names and the mode's
 * Spawnpoint template come from a join.
 *
 * @implements Query<MatchSession>
 */
final class SessionDetailQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewSessions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return MatchSession::withoutBrandScope()
            ->select('game_ops_match_sessions.*')
            ->leftJoin('game_ops_games as games', 'games.id', '=', 'game_ops_match_sessions.game_id')
            ->leftJoin('game_ops_game_modes as modes', 'modes.id', '=', 'game_ops_match_sessions.game_mode_id')
            ->addSelect(['games.name as game_name', 'modes.name as mode_name', 'modes.spawnpoint_template as mode_template'])
            ->with(['deployments' => static fn ($query) => $query->withoutGlobalScopes()->orderByDesc('created_at')->orderByDesc('id')])
            ->whereIn('game_ops_match_sessions.brand_id', $brandIds);
    }
}
