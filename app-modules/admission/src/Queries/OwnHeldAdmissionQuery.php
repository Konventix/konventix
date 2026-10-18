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
 * The holder's single-page ticket file (design §4.1, §7) — the only route
 * that can serve a staff admission, which has no registration. Only the
 * holder: a buyer who handed the ticket on downloads it in the
 * registration's file instead (#316).
 *
 * @implements Query<Admission>
 */
final class OwnHeldAdmissionQuery implements Query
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

        return Admission::query()->where('holder_user_id', $actor->id);
    }
}
