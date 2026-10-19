<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Platform\Caching\BrandCache;
use Konventix\Resources\Data\PlanAvailabilityData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\PlaceState;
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
 */
final class ComputePlanAvailability
{
    /** Display only; the exclusion constraint decides every booking (.ai/rules/seating.md). */
    public const int SHARED_TTL_SECONDS = 3;

    public function handle(ResourceClaim $claim): PlanAvailabilityData
    {
        /** @var array<string, array{0: string, 1: string|null, 2: string|null}> $shared */
        $shared = app(BrandCache::class)->rememberIn(
            $claim->brand_id,
            'seating:'.$claim->event_id,
            'availability',
            fn (): array => $this->sharedMap($claim->brand_id, $claim->event_id),
            self::SHARED_TTL_SECONDS,
        );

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
     * @return array<string, array{0: string, 1: string|null, 2: string|null}> place id => [base, occupant state, occupant registration]
     */
    private function sharedMap(string $brandId, string $eventId): array
    {
        $planIds = Plan::withoutBrandScope()->where('brand_id', $brandId)->where('event_id', $eventId)->pluck('id');

        $places = Resource::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('plan_id', $planIds)
            ->get(['id', 'is_published', 'blocked']);

        $map = [];

        foreach ($places as $place) {
            $map[(string) $place->getKey()] = [
                ($place->is_published && ! $place->blocked) ? PlaceState::Free->value : PlaceState::Unavailable->value,
                null,
                null,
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
                ];
            });

        return $map;
    }
}
