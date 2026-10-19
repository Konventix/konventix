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
 * The one authorisation the seat picker has (seating design §7.4, §9.1, now
 * ADR-0015 R12): the registration's live seat claim whose `registrant_user_id`
 * is the signed-in person. A participant read — `Capability::Authenticated`,
 * and the row rule is the builder. Somebody else's claim, a `released` one
 * (a cancelled or rejected registration has no page any more), another
 * brand's and a registration with no claim are simply absent, so the
 * controllers' `firstOrFail()` answers 404 for all of them and a stranger
 * learns nothing. Where an amendment added a second claim the newest wins.
 *
 * The one argument is the registration id. A non-person actor owns no claims.
 *
 * @implements Query<ResourceClaim>
 */
final class MySeatClaimQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $registrationId = $arguments[0] ?? null;

        if ($actor->type !== ActorType::User || ! is_string($registrationId)) {
            return ResourceClaim::query()->whereKey([]);
        }

        return ResourceClaim::query()
            ->where('registration_id', $registrationId)
            ->where('registrant_user_id', $actor->id)
            ->where('state', '!=', ClaimState::Released)
            ->orderByDesc('created_at');
    }
}
