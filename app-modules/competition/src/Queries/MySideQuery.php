<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The viewer's side of a match (design §10, §11; ADR-0015 step 4, R27): the
 * entrant in one of the match's slots whose team the actor is on, whatever
 * its state — the old `TournamentPages::ownSide()`. Report, confirm,
 * dispute and start speak for this entrant; somebody on no side gets no row
 * and the controller's 404 (R4). Argument `[0]` the match. Ambient brand
 * scope on; a non-user actor reads nothing.
 *
 * @implements Query<Entrant>
 */
final class MySideQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $match = $arguments[0] ?? null;
        $matchId = $match instanceof CompetitionMatch ? $match->id : '';
        $userId = $actor->type === ActorType::User ? $actor->id : '';

        return Entrant::query()
            ->whereIn('id', MatchSlot::query()
                ->select('entrant_id')
                ->where('competition_match_id', $matchId)
                ->whereNotNull('entrant_id'))
            ->whereIn('competition_team_id', CompetitionTeamMember::query()
                ->select('competition_team_id')
                ->where('user_id', $userId));
    }
}
