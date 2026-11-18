<?php

declare(strict_types=1);

namespace Konventix\Competition\Search;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Queries\EntrantsAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Users\AccountFootprintSource;

/**
 * The competition entries an account is on the roster of, on the console's
 * account page (#800), read through the entrant panel's Query
 * (`competition.view-competitions`). An entry's roster is its team's members.
 */
final class EntryFootprintSource implements AccountFootprintSource
{
    public function module(): string
    {
        return 'competition';
    }

    public function key(): string
    {
        return 'competition-entries';
    }

    public function label(): string
    {
        return __('Competition entries');
    }

    public function count(Actor $actor, string $userId, array $brandIds): ?int
    {
        $dispatcher = app(ActionDispatcher::class)->as($actor);

        if (! $dispatcher->canQuery(EntrantsAdminQuery::class)) {
            return null;
        }

        return $dispatcher->query(EntrantsAdminQuery::class, $brandIds)
            ->whereIn('competition_team_id', DB::table('competition_team_members')->where('user_id', $userId)->select('competition_team_id'))
            ->count();
    }
}
