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
 * The competitions an organizer may change, narrowed to the console scope's
 * brands (argument `[0]`, `ConsoleScope::brandIds()`); the controller then
 * holds the row's brand to the module gate (`ScopesToOperator`). Escapes
 * `BrandScope` (ADR-0029).
 *
 * @implements Query<Competition>
 */
final class ConsoleCompetitionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageCompetitions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return Competition::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
