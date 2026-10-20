<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Theme;

/**
 * A theme by id for the public stylesheet route, dispatched as
 * `platform:public` (step-5 R53/R65); the controller compares the content hash.
 *
 * @implements Query<Theme>
 */
final class PublicThemesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Theme::query();
    }
}
