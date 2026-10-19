<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Concerns\NarrowsToConsoleScope;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The dashboard's "unconfirmed scores" overview (ADR-0015 step 4, addendum
 * §7): one grouped row per leaderboard stage of a tournament in
 * `signup_closed` or `running` with score entries neither verified nor
 * rejected — `brand_id`, `competition_id`, `stage_id`, `competition_name`,
 * `stage_name`, `entries`, `oldest_at` (the oldest `updated_at`, what the
 * desk queue shows as submitted) — oldest first. Behind
 * `competition.record-results`, the capability that works the queue.
 * Argument `[0]` brand ULIDs, narrowed to the console scope.
 *
 * @implements Query<ScoreEntry>
 */
final class UnverifiedScoresQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::RecordResults;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return ScoreEntry::withoutBrandScope()
            ->join('competition_stages as s', 's.id', '=', 'competition_score_entries.stage_id')
            ->join('competitions as c', 'c.id', '=', 's.competition_id')
            ->whereIn('competition_score_entries.brand_id', $this->withinScope($actor, $this->brandIdsArgument($arguments)))
            ->whereNull('competition_score_entries.verified_at')
            ->whereNull('competition_score_entries.rejected_at')
            ->whereIn('c.status', [CompetitionStatus::SignupClosed->value, CompetitionStatus::Running->value])
            ->selectRaw('competition_score_entries.brand_id, s.competition_id, competition_score_entries.stage_id, c.name as competition_name, s.name as stage_name')
            ->selectRaw('count(*) as entries, min(competition_score_entries.updated_at) as oldest_at')
            ->groupBy('competition_score_entries.brand_id', 's.competition_id', 'competition_score_entries.stage_id', 'c.name', 's.name')
            ->orderByRaw('min(competition_score_entries.updated_at)')
            ->orderBy('competition_score_entries.stage_id');
    }
}
