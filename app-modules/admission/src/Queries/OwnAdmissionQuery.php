<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Models\Admission;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * One ticket's page (#292 §4.5) is for its holder and for the buyer who
 * manages it, in any state: the controller finds the row here (anybody
 * else: 404, R4) and answers a revoked one with its own 404.
 *
 * @implements Query<Admission>
 */
final class OwnAdmissionQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        if ($actor->type !== ActorType::User) {
            return Admission::query()->whereRaw('1 = 0');
        }

        return Admission::query()
            ->where(fn (Builder $query) => $query->where('holder_user_id', $actor->id)->orWhere('buyer_user_id', $actor->id));
    }
}
