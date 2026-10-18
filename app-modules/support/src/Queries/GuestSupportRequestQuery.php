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
 * The one request a signed guest link names (design §8.2). **The signature is
 * the authorization**, checked by the route's middleware before the
 * controller runs; this Query is what the controller then reads as the
 * system actor `support:guest` (R1). Only a system actor gets the row — a
 * signed-in person has the account list and no use for a link — and a
 * request that was purged is absent, so the controller's `firstOrFail()`
 * answers 404. Argument `[0]` is the request id.
 *
 * @implements Query<SupportRequest>
 */
final class GuestSupportRequestQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $id = $arguments[0] ?? null;

        if ($actor->type !== ActorType::System || ! is_string($id)) {
            return SupportRequest::query()->whereRaw('1 = 0');
        }

        return SupportRequest::query()->whereKey($id);
    }
}
