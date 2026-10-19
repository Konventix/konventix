<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Support\Collection;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;

/**
 * The tickets one claim may seat (#480): the registration's non-revoked
 * tickets, minus those already seated through another live claim of the same
 * registration (an amendment's dialog must not offer the original's ticket
 * again, and vice versa). Ordered by id.
 */
final class ClaimAdmissions
{
    /**
     * @return Collection<int, ResourceAdmission>
     */
    public static function for(ResourceClaim $claim): Collection
    {
        return self::forClaims(new Collection([$claim]))[(string) $claim->getKey()] ?? new Collection;
    }

    /**
     * The same answer for many claims in a bounded number of queries (three,
     * whatever the number of claims), keyed by claim id.
     *
     * @param  Collection<int, ResourceClaim>  $claims
     * @return array<string, Collection<int, ResourceAdmission>>
     */
    public static function forClaims(Collection $claims): array
    {
        if ($claims->isEmpty()) {
            return [];
        }

        $registrationIds = $claims->pluck('registration_id')->unique()->values()->all();
        $brandIds = $claims->pluck('brand_id')->unique()->values()->all();

        $live = ResourceClaim::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->whereIn('registration_id', $registrationIds)
            ->where('state', '!=', ClaimState::Released)
            ->get(['id', 'registration_id']);

        $seatedBy = ResourceBooking::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->whereIn('claim_id', $live->modelKeys())
            ->whereIn('state', BookingState::occupyingValues())
            ->whereNotNull('admission_id')
            ->get(['claim_id', 'admission_id'])
            ->groupBy('claim_id');

        $tickets = ResourceAdmission::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->whereIn('registration_id', $registrationIds)
            ->where('state', '!=', ResourceAdmission::STATE_REVOKED)
            ->orderBy('id')
            ->get()
            ->groupBy('registration_id');

        $result = [];

        foreach ($claims as $claim) {
            $elsewhere = $live
                ->where('registration_id', $claim->registration_id)
                ->where('id', '!=', $claim->getKey())
                ->flatMap(fn (ResourceClaim $other) => ($seatedBy[$other->getKey()] ?? new Collection)->pluck('admission_id'))
                ->flip();

            $result[(string) $claim->getKey()] = ($tickets[$claim->registration_id] ?? new Collection)
                ->reject(fn (ResourceAdmission $ticket): bool => $elsewhere->has($ticket->getKey()))
                ->values();
        }

        return $result;
    }
}
