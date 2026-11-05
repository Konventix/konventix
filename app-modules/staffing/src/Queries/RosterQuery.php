<?php

declare(strict_types=1);

namespace Konventix\Staffing\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Staffing\Concerns\NarrowsToConsoleScope;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Team;

/**
 * The teams of one event for the roster board and the teams page (design
 * §4.1–4.2, #130): by name, each with `shifts_count` over every shift of the
 * team. The argument `[0]` is the `EventSummary` the caller has already
 * resolved in the console scope (`ScopesToOperator::resolveEventSummary()`);
 * the builder is pinned to its brand and event, which is the row
 * authorization (ADR-0015 "Reads"). The board itself is assembled from these
 * rows by `Roster\RosterAssembler`. Escapes `BrandScope` (ADR-0010); the
 * count's subquery escapes it too — `team_id` already pins it to the brand.
 *
 * @implements Query<Team>
 */
final class RosterQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewRoster;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var EventSummary $event */
        $event = $arguments[0];

        return Team::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, [$event->brand_id]))
            ->where('event_id', $event->event_id)
            ->withCount([
                'shifts' => fn ($query) => $query->withoutGlobalScopes(),
                'crewCells' => fn ($query) => $query->withoutGlobalScopes(),
            ])
            ->orderBy('name');
    }
}
