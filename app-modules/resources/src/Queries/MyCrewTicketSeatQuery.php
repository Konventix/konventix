<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceClaim;

/**
 * The crew member's seat behind their crew ticket (#803 follow-up): the live
 * claim marked `source = crew_seat` of the signed-in person, for an admission
 * that is theirs, not revoked and has no registration (a crew ticket), at the
 * claim's event. `MyAdmissionSeatQuery` leaves such tickets out on purpose
 * (no registration, so no claim of the ticket's own); this is the one way a
 * crew ticket finds the registration-level claim of the system-managed seat
 * registration, and the picker it leads to is the registration's own
 * (`MySeatClaimQuery`, `SeatPickController`).
 *
 * A participant read (ADR-0015 R12): somebody else's ticket, a revoked crew
 * ticket, a released claim (the seat was taken back) and a crew member
 * without a seat are simply absent. The one argument is the admission id.
 * A non-person actor holds no tickets.
 *
 * @implements Query<ResourceClaim>
 */
final class MyCrewTicketSeatQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $admissionId = $arguments[0] ?? null;

        if ($actor->type !== ActorType::User || ! is_string($admissionId)) {
            return ResourceClaim::query()->whereKey([]);
        }

        $ownCrewTicket = static fn (): QueryBuilder => ResourceAdmission::query()->toBase()
            ->selectRaw('1')
            ->where('resource_admissions.id', $admissionId)
            ->whereColumn('resource_admissions.event_id', 'resource_claims.event_id')
            ->where('resource_admissions.holder_user_id', $actor->id)
            ->whereNull('resource_admissions.registration_id')
            ->where('resource_admissions.state', '!=', ResourceAdmission::STATE_REVOKED);

        return ResourceClaim::query()
            ->where('source', ResourceClaim::SOURCE_CREW_SEAT)
            ->where('registrant_user_id', $actor->id)
            ->where('state', '!=', ClaimState::Released)
            ->whereExists($ownCrewTicket())
            ->orderByDesc('created_at');
    }
}
