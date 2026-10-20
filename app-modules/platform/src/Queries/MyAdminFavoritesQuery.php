<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\AdminFavorite;

/**
 * The person's own console favourites (step-5 R52): the finder of the
 * removal, so somebody else's favourite answers 404.
 *
 * @implements Query<AdminFavorite>
 */
final class MyAdminFavoritesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return AdminFavorite::query()->where('user_id', $actor->id);
    }
}
