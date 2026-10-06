<?php

declare(strict_types=1);

namespace Konventix\GameOps\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\Game;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The games of the given brands (first argument: list of brand ULIDs) for the
 * catalogue server dialog's game select, behind `manage-servers`: a person who
 * manages servers need not hold `manage-catalogue` to name a server's game.
 *
 * @implements Query<Game>
 */
final class ServerGamesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageServers;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return Game::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->orderBy('name')
            ->orderBy('id');
    }
}
