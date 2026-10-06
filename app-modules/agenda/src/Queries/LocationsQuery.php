<?php

declare(strict_types=1);

namespace Konventix\Agenda\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Agenda\Enums\Permission;
use Konventix\Agenda\Models\EventSummary;
use Konventix\Agenda\Models\Location;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * One event's places in editor order. Argument `[0]` is the event summary the
 * console already resolved through `EventSummariesQuery`: its brand and event
 * pin every row, and the admin host's zero-row `BrandScope` is escaped by hand.
 *
 * @implements Query<Location>
 */
final class LocationsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageAgenda;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var EventSummary $summary */
        $summary = $arguments[0];

        return Location::withoutBrandScope()
            ->where('brand_id', $summary->brand_id)
            ->where('event_id', $summary->event_id)
            ->orderBy('position')
            ->orderBy('name');
    }
}
