<?php

declare(strict_types=1);

namespace Konventix\GameOps\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\StaticServerUsage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The catalogue servers of the given brands (first argument: list of brand
 * ULIDs; the list is the row authorization, ADR-0015 "Reads"), with the
 * game's name and the match that holds each one (`StaticServerUsage::join`).
 * Behind `manage-servers`; the secrets are never selected out of the model's
 * hidden column by any caller.
 *
 * @implements Query<StaticServer>
 */
final class StaticServersQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageServers;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return StaticServerUsage::join(StaticServer::withoutBrandScope())
            ->whereIn('game_ops_static_servers.brand_id', $brandIds);
    }
}
