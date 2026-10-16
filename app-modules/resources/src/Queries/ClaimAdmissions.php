<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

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
        $otherClaimIds = ResourceClaim::withoutBrandScope()
            ->where('registration_id', $claim->registration_id)
            ->where('state', '!=', ClaimState::Released)
            ->whereKeyNot($claim->getKey())
            ->pluck('id')
            ->all();

        $seatedElsewhere = $otherClaimIds === []
            ? []
            : ResourceBooking::withoutBrandScope()
                ->whereIn('claim_id', $otherClaimIds)
                ->whereIn('state', BookingState::occupyingValues())
                ->whereNotNull('admission_id')
                ->pluck('admission_id')
                ->all();

        return ResourceAdmission::withoutBrandScope()
            ->where('registration_id', $claim->registration_id)
            ->where('state', '!=', ResourceAdmission::STATE_REVOKED)
            ->whereNotIn('id', $seatedElsewhere)
            ->orderBy('id')
            ->get();
    }
}
