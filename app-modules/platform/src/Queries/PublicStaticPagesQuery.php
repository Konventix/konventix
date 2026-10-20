<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\StaticPage;

/**
 * Static pages for the public routes, dispatched as `platform:public`
 * (step-5 R53); `PageAccess` decides per viewer as before.
 *
 * @implements Query<StaticPage>
 */
final class PublicStaticPagesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return StaticPage::query();
    }
}
