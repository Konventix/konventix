<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceClaim;

/**
 * The places a seat claim may take (seating design §6.2): a non-deleted,
 * non-blocked place of a published plan of the claim's event whose
 * category the claim allows. A query over the projection, never the plan
 * document. Says nothing about occupancy — the exclusion constraint does.
 *
 * Rows (ADR-0090, design §7.1, D-RES-11): a **row ticket's claim** may take
 * only the places of its own row — none while it holds no row. A **single**
 * claim loses every place of a groups-only row and of a booked row, "booked"
 * as `Plans\RowBookings` defines it (a row claim naming the row that is not
 * released — an unplaced one too, it may take the same row again).
 */
final class EligiblePlaces
{
    /**
     * @param  list<string>|null  $placeIds  null = every eligible place
     * @return Collection<string, BookableResource>
     */
    public function forClaim(ResourceClaim $claim, ?array $placeIds = null): Collection
    {
        return $this->queryForClaim($claim, $placeIds)->get()->keyBy('id');
    }

    /**
     * The same places as a builder, for the console's and the token API's
     * options Queries to narrow further (`ClaimPlaceOptionsQuery`).
     *
     * @param  list<string>|null  $placeIds  null = every eligible place
     * @return Builder<BookableResource>
     */
    public function queryForClaim(ResourceClaim $claim, ?array $placeIds = null): Builder
    {
        return BookableResource::withoutBrandScope()
            ->select('resources.*')
            ->join('resource_plans', 'resource_plans.id', '=', 'resources.plan_id')
            ->where('resources.brand_id', $claim->brand_id)
            ->when($placeIds !== null, fn ($query) => $query->whereIn('resources.id', $placeIds))
            ->whereNull('resources.deleted_at')
            ->where('resources.blocked', false)
            ->whereIn('resources.resource_type_id', $claim->resource_type_ids)
            ->where('resource_plans.event_id', $claim->event_id)
            ->whereNotNull('resource_plans.published_at')
            ->when($claim->isRowClaim(), fn (Builder $query) => $this->inOwnRow($query, $claim))
            ->when(! $claim->isRowClaim(), fn (Builder $query) => $this->outsideRowsClosedToSingles($query, $claim->brand_id))
            ->orderBy('resources.ref');
    }

    /**
     * @param  Builder<BookableResource>  $query
     * @return Builder<BookableResource>
     */
    private function inOwnRow(Builder $query, ResourceClaim $claim): Builder
    {
        return $claim->seat_row_id === null
            ? $query->whereRaw('false')
            : $query->where('resources.seat_row_id', $claim->seat_row_id);
    }

    /**
     * @param  Builder<BookableResource>  $query
     * @return Builder<BookableResource>
     */
    private function outsideRowsClosedToSingles(Builder $query, string $brandId): Builder
    {
        return $query->where(fn (Builder $open) => $open
            ->whereNull('resources.seat_row_id')
            ->orWhere(fn (Builder $inRow) => $inRow
                ->whereNotExists(fn (QueryBuilder $groupsOnly) => $groupsOnly
                    ->from('resource_seat_rows as gr')
                    ->whereColumn('gr.id', 'resources.seat_row_id')
                    ->whereNull('gr.deleted_at')
                    ->where('gr.groups_only', true))
                ->whereNotExists(fn (QueryBuilder $booked) => $booked
                    ->from('resource_claims as rc')
                    ->whereColumn('rc.seat_row_id', 'resources.seat_row_id')
                    ->where('rc.brand_id', $brandId)
                    ->whereNotNull('rc.row_seats_min')
                    ->where('rc.state', '!=', ClaimState::Released->value))));
    }
}
