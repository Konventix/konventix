<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Platform\Caching\BrandCache;
use Konventix\Resources\Data\PlanAvailabilityData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\PlaceState;
use Konventix\Resources\Enums\PublicPlaceState;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\SeatRow;

/**
 * The picker's availability map (design §7.4): one state per place of the
 * claim's event, computed from the projection and the occupying bookings
 * and never from the plan document (design §6.2 — the projection carries
 * no booking state, the document carries no availability).
 *
 * Precedence, highest first: `mine` (a booking of this registration —
 * the registrant must always find their own place, whatever else is true
 * of it), then `held`/`booked` for anybody else's occupying booking, then
 * `unavailable` for a blocked place or one on an unpublished plan, then
 * `free`. Two reads, no join: the place list is short (≤ 2,000 elements
 * per plan, design §12) and the second read is bounded by the first.
 *
 * Brand-scoped through `BelongsToBrand`: this runs on the brand host under
 * the registrant's session, never in the console.
 *
 * The public seat plan (D-RES-07) reads the very same cached map through
 * {@see publicStates()}: free, occupied or blocked per place of one plan,
 * with the occupant's registration id — which the map holds for the
 * picker's `mine` — left behind, so one computation per event and three
 * seconds serves both audiences.
 *
 * **Rows (ADR-0090, D-RES-14).** A place that a row ticket's claim holds,
 * held or confirmed, is a *row place*: the map carries the claim's id (an
 * internal key, never in an answer) and whether the place is in a groups-only
 * row. The picker names such a place "reserved for a row ticket" to everybody
 * who does not own it, and a free place of an empty groups-only row "reserved
 * for groups" to a single ticket; the public plan reads every row place as
 * `blocked`, and {@see publicRowClaims()} says which places one row ticket
 * blocks.
 *
 * **Seats inside a row (#613, design §7.1).** A row is also closed to singles
 * when a row ticket's claim that is not released names it (an expired hold
 * too, `Plans\RowBookings`' "booked"): entry 6 of the map; a single ticket
 * reads its free places "reserved for a row ticket", which is what
 * `EligiblePlaces` refuses. A row ticket's claim, picked per ticket, reads
 * its own row only: the ticket's own seat `mine`, the places the row holds
 * unbound `free`, a place another holder of the row sits on `booked`, and
 * every place outside the row `unavailable` unless somebody occupies it — the
 * same places `EligiblePlaces` lets it take.
 */
final class ComputePlanAvailability
{
    /** Display only; the exclusion constraint decides every booking (.ai/rules/seating.md). */
    public const int SHARED_TTL_SECONDS = 3;

    /**
     * @param  ResourceAdmission|null  $admission  the ticket being seated (#292 §6.4); a row ticket's picker always passes one
     */
    public function handle(ResourceClaim $claim, ?ResourceAdmission $admission = null): PlanAvailabilityData
    {
        $shared = $this->shared($claim->brand_id, $claim->event_id);

        if ($claim->isRowClaim()) {
            return $this->forRowClaim($claim, $admission, $shared);
        }

        // The viewer's own seats are always live.
        $own = array_flip(array_map(strval(...), ResourceBooking::withoutBrandScope()
            ->where('brand_id', $claim->brand_id)
            ->where('registration_id', $claim->registration_id)
            ->whereIn('state', BookingState::occupyingValues())
            ->pluck('resource_id')
            ->all()));

        /** @var array<string, PlaceState> $states */
        $states = [];

        foreach ($shared as $placeId => $entry) {
            [$base, $occupied, $occupant] = $entry;
            // Maps cached before the rows existed have no fifth and sixth key.
            $rowClaimId = $entry[4] ?? null;
            $groupsOnly = $entry[5] ?? false;
            $placeId = (string) $placeId;
            $states[$placeId] = match (true) {
                isset($own[$placeId]) => PlaceState::Mine,
                $occupied !== null && $occupant !== $claim->registration_id => $rowClaimId !== null
                    ? PlaceState::RowReserved
                    : PlaceState::from($occupied),
                $groupsOnly && $base === PlaceState::Free->value => PlaceState::GroupsReserved,
                ($entry[6] ?? false) === true && $base === PlaceState::Free->value => PlaceState::RowReserved,
                default => PlaceState::from($base),
            };
        }

        return new PlanAvailabilityData(
            eventId: $claim->event_id,
            generatedAt: now()->toIso8601String(),
            places: $states,
        );
    }

    /**
     * A row ticket's picker (design §7.1): its own row and nothing else.
     *
     * @param  array<string, array{0: string, 1: string|null, 2: string|null, 3: string|null, 4?: string|null, 5?: bool, 6?: bool}>  $shared
     */
    private function forRowClaim(ResourceClaim $claim, ?ResourceAdmission $admission, array $shared): PlanAvailabilityData
    {
        $bindings = [];

        if ($claim->seat_row_id !== null) {
            foreach (ResourceBooking::withoutBrandScope()
                ->where('brand_id', $claim->brand_id)
                ->where('claim_id', $claim->id)
                ->whereIn('state', BookingState::occupyingValues())
                ->get(['resource_id', 'admission_id']) as $booking) {
                $bindings[(string) $booking->resource_id] = $booking->admission_id;
            }
        }

        /** @var array<string, PlaceState> $states */
        $states = [];

        foreach ($shared as $placeId => $entry) {
            [$base, $occupied] = $entry;
            $placeId = (string) $placeId;

            if (array_key_exists($placeId, $bindings)) {
                $boundTo = $bindings[$placeId];
                $states[$placeId] = match (true) {
                    $boundTo === null => PlaceState::Free,
                    $admission === null || $boundTo === $admission->id => PlaceState::Mine,
                    default => PlaceState::Booked,
                };

                continue;
            }

            $states[$placeId] = match (true) {
                $occupied !== null && ($entry[4] ?? null) !== null => PlaceState::RowReserved,
                $occupied !== null => PlaceState::from($occupied),
                default => PlaceState::Unavailable,
            };
        }

        return new PlanAvailabilityData(
            eventId: $claim->event_id,
            generatedAt: now()->toIso8601String(),
            places: $states,
        );
    }

    /**
     * The state of every place of one plan for a visitor (D-RES-07), keyed by
     * place id: occupied when any occupying booking holds it (held or booked,
     * whoever holds it), else blocked when it is blocked or not published,
     * else free. Identity never leaves the shared map: the occupant's
     * registration id is read past, not copied.
     *
     * A place a row ticket holds is blocked, not occupied (ADR-0090,
     * D-RES-14): the whole row is the group's, and the public plan draws it
     * like any other place nobody else can take.
     *
     * @return array<string, PublicPlaceState>
     */
    public function publicStates(string $brandId, string $eventId, string $planId): array
    {
        $states = [];

        foreach ($this->shared($brandId, $eventId) as $placeId => $entry) {
            [$base, $occupied, , $mapPlanId] = $entry;

            if ($mapPlanId !== $planId) {
                continue;
            }

            $states[(string) $placeId] = match (true) {
                ($entry[4] ?? null) !== null => PublicPlaceState::Blocked,
                $occupied !== null => PublicPlaceState::Occupied,
                $base === PlaceState::Unavailable->value => PublicPlaceState::Blocked,
                default => PublicPlaceState::Free,
            };
        }

        return $states;
    }

    /**
     * The places each row ticket blocks on one plan: claim id => place ids, in
     * the plan's order. The claim id is the key the public answer folds away —
     * `PublicSeatplanReader` turns it into one block per claim and keeps no
     * id, and reads a claim's group name only when the event allows it.
     *
     * @return array<string, list<string>>
     */
    public function publicRowClaims(string $brandId, string $eventId, string $planId): array
    {
        $claims = [];

        foreach ($this->shared($brandId, $eventId) as $placeId => $entry) {
            if ($entry[3] === $planId && ($entry[4] ?? null) !== null) {
                $claims[(string) $entry[4]][] = (string) $placeId;
            }
        }

        return $claims;
    }

    /**
     * The event's shared map, three seconds fresh (stale-while-revalidate
     * past that, one refill at a time — `BrandCache`).
     *
     * @return array<string, array{0: string, 1: string|null, 2: string|null, 3: string|null, 4?: string|null, 5?: bool, 6?: bool}>
     */
    private function shared(string $brandId, string $eventId): array
    {
        /** @var array<string, array{0: string, 1: string|null, 2: string|null, 3: string|null, 4?: string|null, 5?: bool, 6?: bool}> */
        return app(BrandCache::class)->rememberIn(
            $brandId,
            'seating:'.$eventId,
            'availability',
            fn (): array => $this->sharedMap($brandId, $eventId),
            self::SHARED_TTL_SECONDS,
        );
    }

    /**
     * @return array<string, array{0: string, 1: string|null, 2: string|null, 3: string|null, 4: string|null, 5: bool, 6: bool}> place id => [base, occupant state, occupant registration, plan id, the row claim holding it, whether it is in a groups-only row, whether a live row claim names its row]
     */
    private function sharedMap(string $brandId, string $eventId): array
    {
        $planIds = Plan::withoutBrandScope()->where('brand_id', $brandId)->where('event_id', $eventId)->pluck('id');

        $places = Resource::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('plan_id', $planIds)
            ->get(['id', 'plan_id', 'is_published', 'blocked', 'seat_row_id']);

        // Rows that keep singles out (D-RES-11); a dissolved row is not read.
        $groupsOnlyRows = array_flip(array_map(strval(...), SeatRow::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('plan_id', $planIds)
            ->where('groups_only', true)
            ->pluck('id')
            ->all()));

        // Rows a row ticket's claim names that is not released — an expired
        // hold too: they stay closed to singles (#613, `Plans\RowBookings`).
        $namedRows = array_flip(array_map(strval(...), ResourceClaim::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->rowClaims()
            ->whereNotNull('seat_row_id')
            ->where('state', '!=', ClaimState::Released->value)
            ->pluck('seat_row_id')
            ->all()));

        $map = [];

        foreach ($places as $place) {
            $map[(string) $place->getKey()] = [
                ($place->is_published && ! $place->blocked) ? PlaceState::Free->value : PlaceState::Unavailable->value,
                null,
                null,
                $place->plan_id,
                null,
                $place->seat_row_id !== null && isset($groupsOnlyRows[$place->seat_row_id]),
                $place->seat_row_id !== null && isset($namedRows[$place->seat_row_id]),
            ];
        }

        $bookings = ResourceBooking::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('resource_id', $places->modelKeys())
            ->whereIn('state', BookingState::occupyingValues())
            ->get(['resource_id', 'registration_id', 'state', 'claim_id']);

        // Which of the claims behind the bookings are row tickets' (ADR-0090).
        $rowClaims = array_flip(array_map(strval(...), ResourceClaim::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('id', $bookings->pluck('claim_id')->filter()->unique()->values()->all())
            ->whereNotNull('row_seats_min')
            ->pluck('id')
            ->all()));

        $bookings->each(function (ResourceBooking $booking) use (&$map, $rowClaims): void {
            $map[$booking->resource_id] = [
                $map[$booking->resource_id][0],
                $booking->state === BookingState::Held ? PlaceState::Held->value : PlaceState::Booked->value,
                $booking->registration_id,
                $map[$booking->resource_id][3],
                $booking->claim_id !== null && isset($rowClaims[$booking->claim_id]) ? $booking->claim_id : null,
                $map[$booking->resource_id][5],
                $map[$booking->resource_id][6],
            ];
        });

        return $map;
    }
}
