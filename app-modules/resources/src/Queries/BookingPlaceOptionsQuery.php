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
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Support\EligiblePlaces;

/**
 * The places one seat may move to, as the seat card's "Move" and the token
 * API offer them (#279, #739): eligible and free for the seat's claim, never
 * the seat's own place; for a row ticket's seat the places its row holds
 * unbound, in the row's order (ADR-0090, design §7.2). `book-on-behalf`, like
 * the transfer itself.
 *
 * Argument `[0]`: the booking the caller found through `SeatBookingsAdminQuery`;
 * its brand is narrowed to the console scope again. Escapes `BrandScope`
 * (ADR-0029).
 *
 * @implements Query<resource>
 */
final class BookingPlaceOptionsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::BookOnBehalf;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $booking = $arguments[0] ?? null;
        $none = Resource::withoutBrandScope()->whereRaw('false');

        if (! $booking instanceof ResourceBooking || $this->withinScope($actor, [$booking->brand_id]) === []) {
            return $none;
        }

        $claim = ResourceClaim::withoutBrandScope()->find($booking->claim_id);

        if ($claim === null) {
            return $none;
        }

        $places = $claim->isRowClaim()
            ? Resource::withoutBrandScope()
                ->select('resources.*')
                ->where('resources.brand_id', $claim->brand_id)
                ->whereIn('resources.id', ResourceBooking::withoutBrandScope()
                    ->where('claim_id', $claim->id)
                    ->whereNull('admission_id')
                    ->whereIn('state', BookingState::occupyingValues())
                    ->select('resource_id'))
                ->orderBy('resources.seat_row_position')
            : app(EligiblePlaces::class)->queryForClaim($claim)
                ->whereNotExists(fn ($occupying) => $occupying
                    ->from('resource_bookings as b')
                    ->whereColumn('b.resource_id', 'resources.id')
                    ->whereIn('b.state', BookingState::occupyingValues()));

        return $places->where('resources.id', '!=', $booking->resource_id);
    }
}
