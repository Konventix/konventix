<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\SeatRow;

/**
 * Which rows a row ticket can take right now (ADR-0090 point 3, design
 * §6.2 step 2, D-RES-10): the rows of the event's published plans, not
 * dissolved, whose seat count lies in the grant's range, where every live
 * place is published, unblocked and in one of the grant's categories, and
 * no place has an occupying booking overlapping the event window — a seat of
 * another ticket, an operator's reservation or another row's hold rules the
 * row out. "Groups only" rows are offered: they exist for row tickets
 * (D-RES-11).
 *
 * **First fit, smallest fitting row first** (interpretation I3): fewest
 * seats wasted and fewest quota units spent, then plan, the zone of the
 * row's places and the natural order of the label ("Reihe 2" before
 * "Reihe 10"), then id — the same order on every path, so two checkouts
 * reach for the same row first and `SKIP LOCKED` sends the second on.
 *
 * Reads only the projection (`resource_seat_rows`, `resources`,
 * `resource_bookings`), never the document. Runs without a brand (webhook,
 * scheduler, admin host): every query escapes the scope and bounds itself by
 * the brand it is given. The emptiness here is a statement's snapshot; the
 * hold re-checks under the row lock (`emptyMembers()`), and the exclusion
 * constraint decides the rest (design §6.3).
 */
final class FittingSeatRows
{
    /**
     * How many rows fit, read-only (`RowSeating::fittingRows()`). Zero
     * without a projected window: nothing can be booked against no interval.
     *
     * @param  list<string>  $resourceTypeIds
     */
    public function count(string $brandId, string $eventId, array $resourceTypeIds, int $minSeats, int $maxSeats): int
    {
        $window = ResourceEventWindow::forEvent($brandId, $eventId);

        if ($window === null || $resourceTypeIds === [] || $minSeats > $maxSeats) {
            return 0;
        }

        return $this->candidates($brandId, $eventId, $resourceTypeIds, $minSeats, $maxSeats, $window)->count();
    }

    /**
     * Every row that fits right now, read-only, in first-fit order — the
     * rows a row ticket may be moved to (`MoveRowClaim`, design §7.3/§7.4).
     * A snapshot: the move locks and re-checks its target.
     *
     * @param  list<string>  $resourceTypeIds
     * @return Collection<int, SeatRow>
     */
    public function emptyRows(string $brandId, string $eventId, array $resourceTypeIds, int $minSeats, int $maxSeats, ResourceEventWindow $window): Collection
    {
        return $this->emptyRowsQuery($brandId, $eventId, $resourceTypeIds, $minSeats, $maxSeats, $window)->get();
    }

    /**
     * The same rows as a builder, for `RowMoveTargetsQuery`. Nothing fits an
     * empty category list or an upside-down range.
     *
     * @param  list<string>  $resourceTypeIds
     * @return Builder<SeatRow>
     */
    public function emptyRowsQuery(string $brandId, string $eventId, array $resourceTypeIds, int $minSeats, int $maxSeats, ResourceEventWindow $window): Builder
    {
        if ($resourceTypeIds === [] || $minSeats > $maxSeats) {
            return SeatRow::withoutBrandScope()->whereRaw('false');
        }

        return $this->ordered($this->candidates($brandId, $eventId, $resourceTypeIds, $minSeats, $maxSeats, $window));
    }

    /**
     * The next fitting row, locked `FOR UPDATE … SKIP LOCKED`: a row another
     * transaction is taking (or a plan save is changing, `SavePlan` locks the
     * rows it touches) is skipped, never waited for (design §6.3). Rows in
     * `$except` were tried already by this caller.
     *
     * @param  list<string>  $resourceTypeIds
     * @param  list<string>  $except
     */
    public function lockNext(
        string $brandId,
        string $eventId,
        array $resourceTypeIds,
        int $minSeats,
        int $maxSeats,
        ResourceEventWindow $window,
        array $except = [],
        ?string $onlySeatRowId = null,
    ): ?SeatRow {
        if ($resourceTypeIds === [] || $minSeats > $maxSeats) {
            return null;
        }

        return $this->ordered($this->candidates($brandId, $eventId, $resourceTypeIds, $minSeats, $maxSeats, $window))
            ->when($except !== [], fn (Builder $query) => $query->whereNotIn('resource_seat_rows.id', $except))
            ->when($onlySeatRowId !== null, fn (Builder $query) => $query->where('resource_seat_rows.id', $onlySeatRowId))
            ->limit(1)
            ->lock('FOR UPDATE OF resource_seat_rows SKIP LOCKED')
            ->first();
    }

    /**
     * A given row, locked the same way, if it still fits — the row a claim
     * held before its clock ran out, taken again first (design §6.4).
     *
     * @param  list<string>  $resourceTypeIds
     */
    public function lockIfFitting(
        string $seatRowId,
        string $brandId,
        string $eventId,
        array $resourceTypeIds,
        int $minSeats,
        int $maxSeats,
        ResourceEventWindow $window,
    ): ?SeatRow {
        return $this->lockNext($brandId, $eventId, $resourceTypeIds, $minSeats, $maxSeats, $window, onlySeatRowId: $seatRowId);
    }

    /**
     * The row's places in ascending id order — the order every multi-place
     * writer inserts in (design §6.3) — when the row is still completely
     * empty and whole under the lock; null otherwise. A new statement, so it
     * sees what committed since the candidate query's snapshot: it only saves
     * work, the constraint stays the judge.
     *
     * @param  list<string>  $resourceTypeIds
     * @return Collection<int, BookableResource>|null
     */
    public function emptyMembers(SeatRow $row, array $resourceTypeIds, ResourceEventWindow $window): ?Collection
    {
        $members = BookableResource::withoutBrandScope()
            ->where('brand_id', $row->brand_id)
            ->where('seat_row_id', $row->id)
            ->orderBy('id')
            ->get();

        if ($members->count() !== $row->seat_count || $members->count() < 2) {
            return null;
        }

        foreach ($members as $member) {
            if ($member->blocked || ! $member->is_published || ! in_array($member->resource_type_id, $resourceTypeIds, true)) {
                return null;
            }
        }

        $occupied = $this->occupying(DB::table('resource_bookings as b'), $window)
            ->whereIn('b.resource_id', $members->modelKeys())
            ->exists();

        return $occupied ? null : $members;
    }

    /**
     * @param  list<string>  $resourceTypeIds
     * @return Builder<SeatRow>
     */
    private function candidates(string $brandId, string $eventId, array $resourceTypeIds, int $minSeats, int $maxSeats, ResourceEventWindow $window): Builder
    {
        return SeatRow::withoutBrandScope()
            ->select('resource_seat_rows.*')
            ->join('resource_plans', 'resource_plans.id', '=', 'resource_seat_rows.plan_id')
            ->where('resource_seat_rows.brand_id', $brandId)
            ->where('resource_seat_rows.event_id', $eventId)
            ->where('resource_plans.event_id', $eventId)
            ->whereNotNull('resource_plans.published_at')
            ->where('resource_seat_rows.seat_count', '>=', max(2, $minSeats))
            ->where('resource_seat_rows.seat_count', '<=', $maxSeats)
            // Every live place bookable and in the grant's categories.
            ->whereNotExists(fn (QueryBuilder $members) => $members
                ->from('resources as m')
                ->whereColumn('m.seat_row_id', 'resource_seat_rows.id')
                ->whereNull('m.deleted_at')
                ->where(fn (QueryBuilder $unfit) => $unfit
                    ->where('m.blocked', true)
                    ->orWhere('m.is_published', false)
                    ->orWhereNotIn('m.resource_type_id', $resourceTypeIds)))
            // No place occupied in the event window.
            ->whereNotExists(fn (QueryBuilder $bookings) => $this->occupying($bookings->from('resource_bookings as b'), $window)
                ->join('resources as o', 'o.id', '=', 'b.resource_id')
                ->whereColumn('o.seat_row_id', 'resource_seat_rows.id'));
    }

    /**
     * @param  Builder<SeatRow>  $query
     * @return Builder<SeatRow>
     */
    private function ordered(Builder $query): Builder
    {
        return $query
            ->orderBy('resource_seat_rows.seat_count')
            ->orderBy('resource_seat_rows.plan_id')
            ->orderByRaw('(SELECT min(z.zone_id) FROM resources z WHERE z.seat_row_id = resource_seat_rows.id AND z.deleted_at IS NULL) ASC NULLS FIRST')
            ->orderByRaw("regexp_replace(resource_seat_rows.label, '[0-9]+$', '') ASC")
            ->orderByRaw("(substring(resource_seat_rows.label from '[0-9]+$'))::bigint ASC NULLS FIRST")
            ->orderBy('resource_seat_rows.label')
            ->orderBy('resource_seat_rows.id');
    }

    /**
     * Narrows `resource_bookings as b` to occupying bookings overlapping the
     * window, half-open (ADR-0020) — the predicate the exclusion constraint
     * uses.
     */
    private function occupying(QueryBuilder $bookings, ResourceEventWindow $window): QueryBuilder
    {
        return $bookings
            ->whereIn('b.state', BookingState::occupyingValues())
            ->where('b.starts_at', '<', $window->ends_at)
            ->where('b.ends_at', '>', $window->starts_at);
    }
}
