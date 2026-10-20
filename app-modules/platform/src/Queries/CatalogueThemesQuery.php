<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Theme;

/**
 * The operator's theme catalogue: the list and the finder of the catalogue
 * pages (operator-only capability; step-5 Task 9 ruling 1).
 *
 * @implements Query<Theme>
 */
final class CatalogueThemesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageThemeCatalogue;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Theme::query()->catalogue();
    }
}
