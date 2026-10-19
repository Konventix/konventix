<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Concerns\NarrowsToConsoleScope;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The dashboard's "open disputes" overview (ADR-0015 step 4, addendum §7):
 * one grouped row per tournament in `signup_closed` or `running` with
 * matches whose dispute is open — `brand_id`, `competition_id`,
 * `competition_name`, `disputes`, `oldest_at`, `stage_id` (the stage of the
 * oldest open dispute, which the desk opens on) — oldest first. Behind
 * `competition.record-results`, the capability that resolves a dispute
 * before a result exists. Argument `[0]` brand ULIDs, narrowed to the
 * console scope; `BrandScope` is lifted and replaced by that list.
 *
 * @implements Query<CompetitionMatch>
 */
final class OpenDisputesQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::RecordResults;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return CompetitionMatch::withoutBrandScope()
            ->join('competitions as c', 'c.id', '=', 'competition_matches.competition_id')
            ->whereIn('competition_matches.brand_id', $this->withinScope($actor, $this->brandIdsArgument($arguments)))
            ->whereNotNull('competition_matches.disputed_at')
            ->whereNull('competition_matches.dispute_resolved_at')
            ->whereIn('c.status', [CompetitionStatus::SignupClosed->value, CompetitionStatus::Running->value])
            ->selectRaw('competition_matches.brand_id, competition_matches.competition_id, c.name as competition_name')
            ->selectRaw('count(*) as disputes, min(competition_matches.disputed_at) as oldest_at')
            ->selectRaw('(array_agg(competition_matches.stage_id ORDER BY competition_matches.disputed_at, competition_matches.id))[1] as stage_id')
            ->groupBy('competition_matches.brand_id', 'competition_matches.competition_id', 'c.name')
            ->orderByRaw('min(competition_matches.disputed_at)')
            ->orderBy('competition_matches.competition_id');
    }
}
