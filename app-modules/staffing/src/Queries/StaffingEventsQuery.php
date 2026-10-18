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
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\Team;

/**
 * The console's event chooser (design §4.5): the events of the given brands
 * (argument `[0]`: list of brand ULIDs — the console passes the brands of its
 * scope that run Staffing), newest first, each with `teams_count` and
 * `shifts_count` — published and not cancelled, because a cancelled shift is
 * no longer one to fill. The counts are correlated subselects, so the list is
 * one query whatever the number of events. The brand list is the row
 * authorization (ADR-0015 "Reads"); an empty list reads nothing. Escapes
 * `BrandScope` (ADR-0029). The navigation entry names this Query: whoever may
 * run it sees the entry.
 *
 * @implements Query<EventSummary>
 */
final class StaffingEventsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewRoster;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        $summaries = (new EventSummary)->getTable();
        $teams = (new Team)->getTable();
        $shifts = (new Shift)->getTable();

        return EventSummary::withoutBrandScope()
            ->select("{$summaries}.*")
            ->addSelect([
                'teams_count' => Team::withoutBrandScope()
                    ->selectRaw('count(*)')
                    ->whereColumn("{$teams}.brand_id", "{$summaries}.brand_id")
                    ->whereColumn("{$teams}.event_id", "{$summaries}.event_id"),
                'shifts_count' => Shift::withoutBrandScope()
                    ->selectRaw('count(*)')
                    ->whereColumn("{$shifts}.brand_id", "{$summaries}.brand_id")
                    ->whereColumn("{$shifts}.event_id", "{$summaries}.event_id")
                    ->whereNotNull("{$shifts}.published_at")
                    ->whereNull("{$shifts}.cancelled_at"),
            ])
            ->whereIn("{$summaries}.brand_id", $brandIds)
            ->orderByDesc("{$summaries}.starts_at");
    }
}
