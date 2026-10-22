<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceClaim;

/**
 * The live seat claims of one event whose registrant is the signed-in person
 * (D-RES-07): {@see MySeatClaimQuery}'s rule across the event instead of for
 * one registration id. The public seat plan asks it for the places a buyer's
 * group holds that no ticket of the read model is bound to, and for the
 * registration-level picker when a claim has no tickets there yet.
 *
 * The one argument is the event id. A non-person actor owns no claims.
 *
 * @implements Query<ResourceClaim>
 */
final class MyEventSeatClaimsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $eventId = $arguments[0] ?? null;

        if ($actor->type !== ActorType::User || ! is_string($eventId)) {
            return ResourceClaim::query()->whereKey([]);
        }

        return ResourceClaim::query()
            ->where('event_id', $eventId)
            ->where('registrant_user_id', $actor->id)
            ->where('state', '!=', ClaimState::Released)
            ->orderBy('created_at')
            ->orderBy('id');
    }
}
