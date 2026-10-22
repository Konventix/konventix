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
 * The tickets of one event the signed-in person may seat (D-RES-07): the
 * rule of {@see MyAdmissionSeatQuery} — a ticket that is not revoked, belongs
 * to a registration with a live seat claim and is held by this person or
 * managed by them as the claim's registrant — across the whole event instead
 * of for one ticket id. The public seat plan asks it to find the viewer's own
 * places and the per-ticket picker to link to; a stranger's tickets are
 * simply absent.
 *
 * The one argument is the event id. A non-person actor holds no tickets.
 *
 * @implements Query<ResourceAdmission>
 */
final class MyEventSeatTicketsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $eventId = $arguments[0] ?? null;

        if ($actor->type !== ActorType::User || ! is_string($eventId)) {
            return ResourceAdmission::query()->whereKey([]);
        }

        $liveClaim = static fn (): QueryBuilder => ResourceClaim::query()->toBase()
            ->selectRaw('1')
            ->whereColumn('resource_claims.registration_id', 'resource_admissions.registration_id')
            ->where('resource_claims.state', '!=', ClaimState::Released->value);

        return ResourceAdmission::query()
            ->where('event_id', $eventId)
            ->where('state', '!=', ResourceAdmission::STATE_REVOKED)
            ->whereNotNull('registration_id')
            ->whereExists($liveClaim())
            ->where(function (Builder $who) use ($actor, $liveClaim): void {
                $who->where('holder_user_id', $actor->id)
                    ->orWhereExists($liveClaim()->where('resource_claims.registrant_user_id', $actor->id));
            })
            ->orderBy('created_at')
            ->orderBy('id');
    }
}
