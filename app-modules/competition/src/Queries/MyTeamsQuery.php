<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The teams the actor is on (ADR-0015 step 4, R27): "Meine Turniere", the
 * finder of every team write there, and the captain's team on an entry.
 * Behind `platform.authenticated` (spec D2); a team the person is not on is
 * not in the builder, so the controller's `firstOrFail()` answers 404 (R4).
 * The ambient `BrandScope` stays on: the participant pages run on the
 * brand's own host (ADR-0010). Argument `[0]` `bool $captainOnly`
 * (default false). A non-user actor reads nothing: there is no "own".
 *
 * @implements Query<CompetitionTeam>
 */
final class MyTeamsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $captainOnly = (bool) ($arguments[0] ?? false);
        $userId = $actor->type === ActorType::User ? $actor->id : '';

        return CompetitionTeam::query()->whereIn('id', CompetitionTeamMember::query()
            ->select('competition_team_id')
            ->where('user_id', $userId)
            ->when($captainOnly, fn (Builder $members) => $members->where('role', TeamRole::Captain->value)));
    }
}
