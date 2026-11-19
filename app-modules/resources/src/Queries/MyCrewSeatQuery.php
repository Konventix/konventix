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
 * The signed-in person's live crew seat at one event (#803): the
 * registration-level claim of their crew-seat registration, whatever ticket
 * they checked in with. The hub's "My seat" asks this first, because a crew
 * member who also holds a guest ticket (a place in a row ticket, say) sits
 * where the crew seat is, and the guest ticket's own picker cannot lead there
 * (D-CRW-17). The one argument is the event id.
 *
 * @implements Query<ResourceClaim>
 */
final class MyCrewSeatQuery implements Query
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
            ->where('source', ResourceClaim::SOURCE_CREW_SEAT)
            ->where('registrant_user_id', $actor->id)
            ->where('event_id', $eventId)
            ->where('state', '!=', ClaimState::Released)
            ->orderByDesc('created_at');
    }
}
