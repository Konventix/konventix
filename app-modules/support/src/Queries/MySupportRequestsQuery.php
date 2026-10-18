<?php

declare(strict_types=1);

namespace Konventix\Support\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Support\Models\SupportRequest;

/**
 * The signed-in reporter's own requests (design §8.1). **Authorization is
 * ownership and nothing else**: `user_id` is the actor's id, so somebody
 * else's report, a guest's report (no owner) and a report whose `user_id`
 * the GDPR handler nulled (§10.5) are simply absent — the controller's
 * `firstOrFail()` answers 404 rather than 403, because a 403 on an
 * eight-character reference is an answer about whether it exists (R4).
 *
 * No brand filter, and that is deliberate: a report is about the platform,
 * filed from wherever the person happened to be standing.
 *
 * @implements Query<SupportRequest>
 */
final class MySupportRequestsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        if ($actor->type !== ActorType::User) {
            return SupportRequest::query()->whereRaw('1 = 0');
        }

        return SupportRequest::query()->where('user_id', $actor->id);
    }
}
