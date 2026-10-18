<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Concerns\NarrowsToConsoleScope;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The admissions of one event (argument `[0]`: the event's ULID) behind the
 * admission figures — the event dashboard's stats card and the console
 * dashboard's checked-in card (addendum §4). Narrowed to the brand of the
 * event's summary within the console scope: an event of a brand outside the
 * scope, or one Admission holds no summary of, reads no rows. A plain builder
 * without joins or order; `Stats\EventAdmissionStats` computes the figures
 * from it. Escapes `BrandScope` (ADR-0029).
 *
 * @implements Query<Admission>
 */
final class EventAdmissionStatsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewAdmissions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $eventId = (string) $arguments[0];

        /** @var list<string> $summaryBrandIds */
        $summaryBrandIds = EventSummary::withoutBrandScope()
            ->where('event_id', $eventId)
            ->pluck('brand_id')
            ->map(static fn (mixed $brandId): string => (string) $brandId)
            ->values()
            ->all();

        return Admission::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, $summaryBrandIds))
            ->where('event_id', $eventId);
    }
}
