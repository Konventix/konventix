<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Queries\SeatBookingsAdminQuery;
use Konventix\Resources\Queries\SeatClaimsAdminQuery;

/**
 * What the token API's seating controllers share, and only lookups (#739): the
 * brand of the path (`ResolveApiBrand`, inside the token's scope) as the
 * console-scope list the console Queries take, and the rows below it found
 * through the same finder Queries as the console. The Query is asked first, so
 * a token without the capability gets 403 whether or not the row exists; a
 * row of another brand is simply not in the builder (404).
 */
trait ResolvesSeatingRows
{
    /** @return list<string> */
    private function brandIds(Request $request): array
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        return [(string) $brand->getKey()];
    }

    private function claim(ActionDispatcher $dispatcher, Request $request, string $claim): ResourceClaim
    {
        $query = $dispatcher->query(SeatClaimsAdminQuery::class, $this->brandIds($request));
        abort_unless(Str::isUlid($claim), 404);

        /** @var ResourceClaim */
        return $query->findOrFail($claim);
    }

    private function booking(ActionDispatcher $dispatcher, Request $request, string $booking): ResourceBooking
    {
        $query = $dispatcher->query(SeatBookingsAdminQuery::class, $this->brandIds($request));
        abort_unless(Str::isUlid($booking), 404);

        /** @var ResourceBooking */
        return $query->findOrFail($booking);
    }

    /**
     * @param  class-string<Query<Plan>>  $queryClass  the console's plan finder: `PlansAdminQuery` (`manage-plans`) or `PlansViewQuery` (`view-resources`)
     */
    private function plan(ActionDispatcher $dispatcher, Request $request, string $queryClass, string $plan): Plan
    {
        $query = $dispatcher->query($queryClass, $this->brandIds($request));
        abort_unless(Str::isUlid($plan), 404);

        /** @var Plan */
        return $query->findOrFail($plan);
    }
}
