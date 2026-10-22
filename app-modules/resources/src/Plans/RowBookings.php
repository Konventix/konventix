<?php

declare(strict_types=1);

namespace Konventix\Resources\Plans;

use Konventix\Resources\Data\PlanDocumentData;
use Konventix\Resources\Data\PlanElementData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\ElementKind;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\SeatRow;

/**
 * What the bookings say about the rows of a plan (ADR-0090): which rows a row
 * claim holds, and which places of a groups-only row singles already sit in.
 * Read by `PlanConflicts` (a booked row may not be thinned), the plan save's
 * warnings and the editor's row states — one definition of "booked" for all
 * three.
 *
 * A **booked row** is one that a claim names (`resource_claims.seat_row_id`)
 * and that is not `released`. A claim that went back to `unplaced` (a hold
 * that ran out) still counts: it may take the same row again, and a plan that
 * thinned the row meanwhile would break exactly that (design §6.4). Reading
 * the claim rather than its bookings is what makes a row booked the moment
 * the claim exists, before the first place is held.
 *
 * Runs on the admin host without a brand: every query escapes the scope and
 * bounds itself by the plan's brand.
 */
final class RowBookings
{
    /**
     * The rows of the plan that a live row claim holds: row id => claim ids.
     * With `$lock` the claims are locked `FOR UPDATE` (the save's second
     * read, inside its transaction).
     *
     * @return array<string, list<string>>
     */
    public function heldRows(Plan $plan, bool $lock = false): array
    {
        $query = ResourceClaim::withoutBrandScope()
            ->where('brand_id', $plan->brand_id)
            ->whereNotNull('seat_row_id')
            ->where('state', '!=', ClaimState::Released->value)
            ->whereIn('seat_row_id', SeatRow::withoutBrandScope()
                ->withTrashed()
                ->where('plan_id', $plan->id)
                ->select('id'))
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $held = [];

        foreach ($query->get(['id', 'seat_row_id']) as $claim) {
            $held[(string) $claim->seat_row_id][] = $claim->id;
        }

        return $held;
    }

    /**
     * The occupying bookings of the given claims, per claim, in id order.
     *
     * @param  list<string>  $claimIds
     * @return list<ResourceBooking>
     */
    public function bookingsOf(Plan $plan, array $claimIds, bool $lock = false): array
    {
        if ($claimIds === []) {
            return [];
        }

        $query = ResourceBooking::withoutBrandScope()
            ->forBrand($plan->brand_id)
            ->whereIn('claim_id', $claimIds)
            ->whereIn('state', BookingState::occupyingValues())
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return array_values($query->get()->all());
    }

    /**
     * The places of the document's groups-only rows that an occupying booking
     * of something other than a row claim already holds — singles that were
     * seated before the row became groups-only (they stay, D-RES-11). The
     * save warns about them (`row_groups_only_occupied`).
     *
     * @return list<string> place ids
     */
    public function takenBySingles(Plan $plan, PlanDocumentData $document): array
    {
        $groupsOnly = [];

        foreach ($document->seatRows as $row) {
            if ($row->groupsOnly) {
                $groupsOnly[$row->id] = true;
            }
        }

        if ($groupsOnly === []) {
            return [];
        }

        $placeIds = array_values(array_map(
            static fn (PlanElementData $element): string => $element->id,
            array_filter(
                $document->elements,
                static fn (PlanElementData $element): bool => $element->kind === ElementKind::Place
                    && $element->seatRowId !== null
                    && isset($groupsOnly[$element->seatRowId]),
            ),
        ));

        if ($placeIds === []) {
            return [];
        }

        $rowClaimIds = ResourceClaim::withoutBrandScope()
            ->where('brand_id', $plan->brand_id)
            ->whereNotNull('seat_row_id')
            ->select('id');

        /** @var list<string> $taken */
        $taken = ResourceBooking::withoutBrandScope()
            ->forBrand($plan->brand_id)
            ->whereIn('resource_id', $placeIds)
            ->whereIn('state', BookingState::occupyingValues())
            ->where(fn ($query) => $query
                ->whereNull('claim_id')
                ->orWhereNotIn('claim_id', $rowClaimIds))
            ->pluck('resource_id')
            ->unique()
            ->values()
            ->all();

        sort($taken, SORT_STRING);

        return $taken;
    }
}
