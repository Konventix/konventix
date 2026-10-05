<?php

declare(strict_types=1);

namespace Konventix\GameOps\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\Game;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Scopes\BrandScope;

/**
 * The games of the given brands (first argument: list of brand ULIDs), with
 * how many modes each has. The brand list *is* the row authorization
 * (ADR-0015 "Reads"): the console passes the brands of its scope.
 *
 * @implements Query<Game>
 */
final class GamesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageCatalogue;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return Game::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->withCount(['modes' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)]);
    }
}
