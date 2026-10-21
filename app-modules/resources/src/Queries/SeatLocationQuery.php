<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;

/**
 * The seats that are taken at one event (D-RES-04, F3c): every occupying
 * booking of the event's claims, for the check-in desks to find out which
 * places belong to a ticket or to a person. The caller narrows it to the
 * ticket or the people it asks about (`SeatLocationReader`); nothing here
 * says who sits where, and nothing is written through it. An operator
 * reservation has no claim and so never appears: it is nobody's seat.
 *
 * Arguments: `[0]` the brand ULIDs (`ConsoleScope::brandIds()`), narrowed to
 * the console scope (`NarrowsToConsoleScope`), `[1]` the event ULID. Escapes
 * `BrandScope` (ADR-0029): the console has no brand.
 *
 * @implements Query<ResourceBooking>
 */
final class SeatLocationQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewResources;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $requested */
        $requested = $arguments[0] ?? [];
        $brandIds = $this->withinScope($actor, $requested);
        $eventId = (string) ($arguments[1] ?? '');

        return ResourceBooking::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->whereIn('state', BookingState::occupyingValues())
            ->whereIn('claim_id', ResourceClaim::withoutBrandScope()
                ->whereIn('brand_id', $brandIds)
                ->where('event_id', $eventId)
                ->select('id'));
    }
}
