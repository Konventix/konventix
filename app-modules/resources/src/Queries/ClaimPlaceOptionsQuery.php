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
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Support\EligiblePlaces;

/**
 * The places an organiser may put a claim on, as the placement dialog and the
 * token API's place options offer them (#279, #739): eligible for the claim
 * (`EligiblePlaces`: published, unblocked, its categories, its row) and free
 * of every occupying booking. Reading them takes `book-on-behalf`, like
 * placing; before this Query the console asked `can()` in its controller and
 * read through a service.
 *
 * Argument `[0]`: the claim the caller found through `SeatClaimsAdminQuery`.
 * Its brand is narrowed to the console scope again, so a claim of a brand the
 * caller does not work in reads as no places. Escapes `BrandScope` (ADR-0029).
 *
 * @implements Query<resource>
 */
final class ClaimPlaceOptionsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::BookOnBehalf;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $claim = $arguments[0] ?? null;

        if (! $claim instanceof ResourceClaim || $this->withinScope($actor, [$claim->brand_id]) === []) {
            return Resource::withoutBrandScope()->whereRaw('false');
        }

        return app(EligiblePlaces::class)->queryForClaim($claim)
            ->whereNotExists(fn ($booking) => $booking
                ->from('resource_bookings as b')
                ->whereColumn('b.resource_id', 'resources.id')
                ->whereIn('b.state', BookingState::occupyingValues()));
    }
}
