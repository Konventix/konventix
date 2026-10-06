<?php

declare(strict_types=1);

namespace Konventix\GameOps\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The connections of the given brands (first argument: list of brand
 * ULIDs), ordered by brand and kind. Behind the module's most sensitive
 * capability, because the rows are the credentials (design §10).
 *
 * @implements Query<GameOpsConnection>
 */
final class ConnectionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageConnections;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return GameOpsConnection::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->orderBy('brand_id')
            ->orderBy('kind');
    }
}
