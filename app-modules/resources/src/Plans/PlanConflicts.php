<?php

declare(strict_types=1);

namespace Konventix\Resources\Plans;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Konventix\Resources\Data\PlanConflictBookingData;
use Konventix\Resources\Data\PlanConflictData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ConflictReason;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\SeatRow;

/**
 * Occupied places a save would delete, recategorise or block (design §6.1
 * step 4, §6.3). "Occupied" is a booking in `held` or `confirmed` — the
 * same predicate the exclusion constraint uses.
 *
 * Runs twice per save: once read-only before any lock, so a refused save
 * costs nothing, and once inside the transaction with `FOR UPDATE` on the
 * bookings, so a place booked in between still surfaces.
 *
 * A **booked row** (ADR-0090, design §4.3; `RowBookings::heldRows()`) is
 * judged as a whole and before its places: a save that adds a place to it,
 * takes one from it, deletes the row, or deletes, blocks or recategorises one
 * of its places is a `row_booked` conflict — one per row, with no `release`
 * resolution, because releasing a place would thin a row ticket. The places
 * of a booked row therefore never get a conflict of their own. Label and
 * groups-only changes touch no place and are never a conflict.
 */
final class PlanConflicts
{
    public function __construct(private readonly RowBookings $rowBookings) {}

    /**
     * @return list<PlanConflictData>
     */
    public function detect(Plan $plan, PlanDiffResult $diff, bool $lock = false): array
    {
        $held = $this->rowBookings->heldRows($plan, $lock);

        /** @var array<string, ConflictReason> $reasons */
        $reasons = [];

        foreach ($diff->removed as $id) {
            $reasons[$id] = ConflictReason::Deleted;
        }

        foreach ($diff->changed as $id => $fields) {
            if (in_array('resource_type_id', $fields, true)) {
                $reasons[$id] = ConflictReason::CategoryChanged;

                continue;
            }

            if (in_array('blocked', $fields, true) && $diff->rows[$id]['blocked'] === true) {
                $reasons[$id] = ConflictReason::Blocked;
            }
        }

        $rowConflicts = [];

        if ($held !== []) {
            // The row speaks for its places: a member of a booked row is never
            // offered a release of its own.
            foreach (array_keys($reasons) as $id) {
                if (isset($diff->current[$id]) && isset($held[(string) $diff->current[$id]->seat_row_id])) {
                    unset($reasons[$id]);
                }
            }

            $rowConflicts = $this->rowConflicts($plan, $diff, $held, $lock);
        }

        if ($reasons === []) {
            return $rowConflicts;
        }

        $query = ResourceBooking::withoutBrandScope()
            ->forBrand($plan->brand_id)
            ->whereIn('resource_id', array_keys($reasons))
            ->whereIn('state', BookingState::occupyingValues())
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        // groupBy()'s outer container is a plain Support\Collection, not an
        // Eloquent\Collection: Eloquent\Collection's TModel generic bound
        // requires a Model, which a nested Collection of bookings is not.
        /** @var SupportCollection<string, Collection<int, ResourceBooking>> $bookings */
        $bookings = $query->get()->groupBy('resource_id');

        $conflicts = [];

        foreach ($reasons as $placeId => $reason) {
            $occupying = $bookings->get($placeId);

            if ($occupying === null || $occupying->isEmpty()) {
                continue;
            }

            $existing = $diff->current[$placeId];

            $conflicts[] = new PlanConflictData(
                placeId: $placeId,
                ref: $existing->ref,
                label: $existing->label,
                reason: $reason,
                bookings: array_values($occupying->map(fn (ResourceBooking $booking): PlanConflictBookingData => new PlanConflictBookingData(
                    bookingId: $booking->id,
                    holderType: $booking->holder_type,
                    registrationId: $booking->registration_id,
                    claimId: $booking->claim_id,
                ))->all()),
            );
        }

        usort($conflicts, fn (PlanConflictData $a, PlanConflictData $b): int => strcmp($a->placeId, $b->placeId));

        return [...$conflicts, ...$rowConflicts];
    }

    /**
     * One conflict per booked row the save would change, in row id order.
     *
     * The change is read off the projection and the document: the places the
     * row has now (`resources.seat_row_id`, live ones) against the places the
     * document gives it; a place that left or joined is a change, and so is
     * one that stays but is deleted, newly blocked or recategorised. Position
     * shifts, label and groups-only never are.
     *
     * @param  array<string, list<string>>  $held  row id => claim ids
     * @return list<PlanConflictData>
     */
    private function rowConflicts(Plan $plan, PlanDiffResult $diff, array $held, bool $lock): array
    {
        /** @var array<string, list<string>> $before */
        $before = [];

        foreach ($diff->current as $id => $existing) {
            if ($existing->deleted_at === null && $existing->seat_row_id !== null && isset($held[$existing->seat_row_id])) {
                $before[$existing->seat_row_id][] = $id;
            }
        }

        /** @var array<string, list<string>> $after */
        $after = [];

        foreach ($diff->rows as $id => $row) {
            if ($row['seat_row_id'] !== null && isset($held[$row['seat_row_id']])) {
                $after[$row['seat_row_id']][] = $id;
            }
        }

        $rowIds = array_keys($held);
        sort($rowIds, SORT_STRING);

        /** @var array<string, string> $labels */
        $labels = SeatRow::withoutBrandScope()
            ->withTrashed()
            ->whereIn('id', $rowIds)
            ->pluck('label', 'id')
            ->all();

        $conflicts = [];

        foreach ($rowIds as $rowId) {
            $was = $before[$rowId] ?? [];
            $is = $after[$rowId] ?? [];

            $touched = [...array_diff($was, $is), ...array_diff($is, $was)];

            foreach (array_intersect($was, $is) as $id) {
                $fields = $diff->changed[$id] ?? [];

                if (in_array('resource_type_id', $fields, true)
                    || (in_array('blocked', $fields, true) && $diff->rows[$id]['blocked'] === true)) {
                    $touched[] = $id;
                }
            }

            if ($touched === []) {
                continue;
            }

            sort($touched, SORT_STRING);
            $first = $touched[0];

            $conflicts[] = new PlanConflictData(
                placeId: $first,
                ref: isset($diff->current[$first]) ? $diff->current[$first]->ref : ($diff->rows[$first]['ref'] ?? null),
                label: isset($diff->current[$first]) ? $diff->current[$first]->label : ($diff->rows[$first]['label'] ?? $first),
                reason: ConflictReason::RowBooked,
                bookings: array_map(
                    fn (ResourceBooking $booking): PlanConflictBookingData => new PlanConflictBookingData(
                        bookingId: $booking->id,
                        holderType: $booking->holder_type,
                        registrationId: $booking->registration_id,
                        claimId: $booking->claim_id,
                    ),
                    $this->rowBookings->bookingsOf($plan, $held[$rowId], $lock),
                ),
                rowId: $rowId,
                rowLabel: $labels[$rowId] ?? null,
            );
        }

        return $conflicts;
    }
}
