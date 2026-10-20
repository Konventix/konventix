<?php

declare(strict_types=1);

namespace Konventix\Identity\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The signed-in person's membership of the brand the request resolved
 * (step-5 R52). `BrandMembership` is brand-scoped, so on a brand host this is
 * at most one row and on the console host none — what the profile page read
 * before.
 *
 * @implements Query<BrandMembership>
 */
final class MyMembershipQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return BrandMembership::query()->where('user_id', $actor->id);
    }
}
