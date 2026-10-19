<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The entrants of a team the actor is on, at an event that is public
 * (ADR-0015 step 4, R27): the old `findOwnEntrant()` of "Meine Turniere" as
 * a Query, so an entry at a draft or cancelled event takes no write by id
 * (fix wave B, item 3) and a stranger's entry answers 404 (R4). Behind
 * `platform.authenticated`; ambient `BrandScope` on. A non-user actor reads
 * nothing.
 *
 * @implements Query<Entrant>
 */
final class MyEntrantsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $userId = $actor->type === ActorType::User ? $actor->id : '';

        return Entrant::query()->whereIn('competition_team_id', CompetitionTeam::query()
            ->select('id')
            ->whereIn('id', CompetitionTeamMember::query()->select('competition_team_id')->where('user_id', $userId))
            ->whereIn('event_id', EventSummary::query()->publiclyVisible()->select('event_id')));
    }
}
