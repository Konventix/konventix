<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use Illuminate\Support\Collection;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceClaim;

/**
 * The places a seat claim may take (seating design §6.2): a non-deleted,
 * non-blocked place of a published plan of the claim's event whose
 * category the claim allows. A query over the projection, never the plan
 * document. Says nothing about occupancy — the exclusion constraint does.
 */
final class EligiblePlaces
{
    /**
     * @param  list<string>|null  $placeIds  null = every eligible place
     * @return Collection<string, BookableResource>
     */
    public function forClaim(ResourceClaim $claim, ?array $placeIds = null): Collection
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
            ->orderBy('resources.ref')
            ->get()
            ->keyBy('id');
    }
}
