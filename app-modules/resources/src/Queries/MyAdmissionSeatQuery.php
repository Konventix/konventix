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
 * The per-ticket picker's one authorisation (#292 §6.4, ADR-0015 R12): the
 * admission's row in this module's read model — not revoked, belonging to a
 * registration that still has a live seat claim — that the signed-in person
 * may seat: its holder, or the registrant of the claim (the buyer who manages
 * the group). Absent for anybody else, for a revoked ticket, for a crew
 * admission (no registration, so never a claim) and for a registration whose
 * claim was released; the controllers' `firstOrFail()` answers 404 for all of
 * them. The hub's "My seat" link asks the same Query.
 *
 * The one argument is the admission id. A non-person actor holds no tickets.
 *
 * @implements Query<ResourceAdmission>
 */
final class MyAdmissionSeatQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $admissionId = $arguments[0] ?? null;

        if ($actor->type !== ActorType::User || ! is_string($admissionId)) {
            return ResourceAdmission::query()->whereKey([]);
        }

        $liveClaim = static fn (): QueryBuilder => ResourceClaim::query()->toBase()
            ->selectRaw('1')
            ->whereColumn('resource_claims.registration_id', 'resource_admissions.registration_id')
            ->where('resource_claims.state', '!=', ClaimState::Released->value);

        return ResourceAdmission::query()
            ->whereKey($admissionId)
            ->where('state', '!=', ResourceAdmission::STATE_REVOKED)
            ->whereNotNull('registration_id')
            ->whereExists($liveClaim())
            ->where(function (Builder $who) use ($actor, $liveClaim): void {
                $who->where('holder_user_id', $actor->id)
                    ->orWhereExists($liveClaim()->where('resource_claims.registrant_user_id', $actor->id));
            });
    }
}
