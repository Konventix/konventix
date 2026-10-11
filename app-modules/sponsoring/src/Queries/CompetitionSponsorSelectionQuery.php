<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Models\CompetitionSponsor;
use Konventix\Sponsoring\Models\CompetitionSummary;

/**
 * One competition's chosen sponsors in the organizer's order. Argument `[0]`
 * is the `CompetitionSummary` the console resolved through
 * `CompetitionSummariesQuery`: its brand and competition pin every row.
 *
 * @implements Query<CompetitionSponsor>
 */
final class CompetitionSponsorSelectionQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::SelectEventSponsors;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var CompetitionSummary $summary */
        $summary = $arguments[0];

        return CompetitionSponsor::withoutBrandScope()
            ->forBrand($summary->brand_id)
            ->where('competition_id', $summary->competition_id)
            ->orderBy('position');
    }
}
