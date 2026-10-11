<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionPrize;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * One competition's prizes in the organizer's order, for the editor.
 * Argument `[0]` is the competition the console already resolved; its brand
 * and id pin every row.
 *
 * @implements Query<CompetitionPrize>
 */
final class CompetitionPrizesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewCompetitions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var Competition $competition */
        $competition = $arguments[0];

        return CompetitionPrize::withoutBrandScope()
            ->forBrand($competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->orderBy('position');
    }
}
