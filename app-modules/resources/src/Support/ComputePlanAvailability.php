<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Platform\Caching\BrandCache;
use Konventix\Resources\Data\PlanAvailabilityData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\PlaceState;
use Konventix\Resources\Enums\PublicPlaceState;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;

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
 */
final class ComputePlanAvailability
{
    /** Display only; the exclusion constraint decides every booking (.ai/rules/seating.md). */
    public const int SHARED_TTL_SECONDS = 3;

    public function handle(ResourceClaim $claim): PlanAvailabilityData
    {
        $shared = $this->shared($claim->brand_id, $claim->event_id);

        // The viewer's own seats are always live.
        $own = array_flip(array_map(strval(...), ResourceBooking::withoutBrandScope()
            ->where('brand_id', $claim->brand_id)
            ->where('registration_id', $claim->registration_id)
            ->whereIn('state', BookingState::occupyingValues())
            ->pluck('resource_id')
            ->all()));

        /** @var array<string, PlaceState> $states */
        $states = [];

        foreach ($shared as $placeId => [$base, $occupied, $occupant]) {
            $placeId = (string) $placeId;
            $states[$placeId] = match (true) {
                isset($own[$placeId]) => PlaceState::Mine,
                $occupied !== null && $occupant !== $claim->registration_id => PlaceState::from($occupied),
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
     * The state of every place of one plan for a visitor (D-RES-07), keyed by
     * place id: occupied when any occupying booking holds it (held or booked,
     * whoever holds it), else blocked when it is blocked or not published,
     * else free. Identity never leaves the shared map: the occupant's
     * registration id is read past, not copied.
     *
     * @return array<string, PublicPlaceState>
     */
    public function publicStates(string $brandId, string $eventId, string $planId): array
    {
        $states = [];

        foreach ($this->shared($brandId, $eventId) as $placeId => [$base, $occupied, , $mapPlanId]) {
            if ($mapPlanId !== $planId) {
                continue;
            }

            $states[(string) $placeId] = match (true) {
                $occupied !== null => PublicPlaceState::Occupied,
                $base === PlaceState::Unavailable->value => PublicPlaceState::Blocked,
                default => PublicPlaceState::Free,
            };
        }

        return $states;
    }

    /**
     * The event's shared map, three seconds fresh (stale-while-revalidate
     * past that, one refill at a time — `BrandCache`).
     *
     * @return array<string, array{0: string, 1: string|null, 2: string|null, 3: string|null}>
     */
    private function shared(string $brandId, string $eventId): array
    {
        /** @var array<string, array{0: string, 1: string|null, 2: string|null, 3: string|null}> */
        return app(BrandCache::class)->rememberIn(
            $brandId,
            'seating:'.$eventId,
            'availability',
            fn (): array => $this->sharedMap($brandId, $eventId),
            self::SHARED_TTL_SECONDS,
        );
    }

    /**
     * @return array<string, array{0: string, 1: string|null, 2: string|null, 3: string|null}> place id => [base, occupant state, occupant registration, plan id]
     */
    private function sharedMap(string $brandId, string $eventId): array
    {
        $planIds = Plan::withoutBrandScope()->where('brand_id', $brandId)->where('event_id', $eventId)->pluck('id');

        $places = Resource::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('plan_id', $planIds)
            ->get(['id', 'plan_id', 'is_published', 'blocked']);

        $map = [];

        foreach ($places as $place) {
            $map[(string) $place->getKey()] = [
                ($place->is_published && ! $place->blocked) ? PlaceState::Free->value : PlaceState::Unavailable->value,
                null,
                null,
                $place->plan_id,
            ];
        }

        ResourceBooking::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('resource_id', $places->modelKeys())
            ->whereIn('state', BookingState::occupyingValues())
            ->get(['resource_id', 'registration_id', 'state'])
            ->each(function (ResourceBooking $booking) use (&$map): void {
                $map[$booking->resource_id] = [
                    $map[$booking->resource_id][0],
                    $booking->state === BookingState::Held ? PlaceState::Held->value : PlaceState::Booked->value,
                    $booking->registration_id,
                    $map[$booking->resource_id][3],
                ];
            });

        return $map;
    }
}
