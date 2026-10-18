<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The tickets the signed-in person bought but does not hold (#292 §4.5): a
 * manager who holds none of their group's tickets still needs a way in.
 * Ownership (`buyer_user_id`) is the whole rule; a revoked one is gone.
 *
 * @implements Query<Admission>
 */
final class ManagedAdmissionsQuery implements Query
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
            ->where('buyer_user_id', $actor->id)
            ->where(fn (Builder $query) => $query->whereNull('holder_user_id')->orWhere('holder_user_id', '!=', $actor->id))
            ->where('state', '!=', AdmissionState::Revoked);
    }
}
