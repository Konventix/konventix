<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\EventSummary;

/**
 * One event's chosen sponsors in the organizer's order (D-SPO-03). Argument
 * `[0]` is the `EventSummary` the console resolved through
 * `EventSummariesQuery`: its brand and event pin every row.
 *
 * @implements Query<EventSponsor>
 */
final class EventSponsorSelectionQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::SelectEventSponsors;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var EventSummary $summary */
        $summary = $arguments[0];

        return EventSponsor::withoutBrandScope()
            ->forBrand($summary->brand_id)
            ->where('event_id', $summary->event_id)
            ->orderBy('position');
    }
}
