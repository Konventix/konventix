<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Concerns\NarrowsToConsoleScope;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\Entrant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The desk's check-in list (design §6, §9; ADR-0015 step 4, R26): the
 * registered and checked-in entrants of the given brands (argument `[0]`,
 * narrowed to the console scope), behind `competition.check-in-entrants` —
 * the page's own capability, asked before the competition is found so a
 * console account without it reads 403 whatever it asks for. The caller
 * pins the competition.
 *
 * @implements Query<Entrant>
 */
final class CheckInListQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::CheckInEntrants;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Entrant::withoutBrandScope()->whereIn('brand_id', $this->withinScope($actor, $this->brandIdsArgument($arguments)))
            ->whereIn('state', [EntrantState::Registered->value, EntrantState::CheckedIn->value]);
    }
}
