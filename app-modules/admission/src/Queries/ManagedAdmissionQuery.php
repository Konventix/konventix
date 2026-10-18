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
 * The ticket manager's row (#292 §4.3): an admission the signed-in person
 * bought, in any state — the Actions refuse what may not change. Replaces
 * `Http\Concerns\FindsManagedAdmission`; a ticket somebody else bought,
 * the holder's own included, answers 404 instead of 403 (§5 #2, R4).
 *
 * @implements Query<Admission>
 */
final class ManagedAdmissionQuery implements Query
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

        return Admission::query()->where('buyer_user_id', $actor->id);
    }
}
