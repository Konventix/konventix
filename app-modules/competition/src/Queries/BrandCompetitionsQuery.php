<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\Competition;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The competitions of the console scope's brands (argument `[0]`) for the
 * "Competition prizes" block editor, for anyone who may see competitions.
 *
 * @implements Query<Competition>
 */
final class BrandCompetitionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewCompetitions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return Competition::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
