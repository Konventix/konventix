<?php

declare(strict_types=1);

namespace Konventix\GameOps\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The catalogue server a Minecraft chat webhook names (first argument: its
 * ULID), read without the brand scope: the webhook arrives on a host where
 * no brand resolves. Run as `game-ops:webhook-minecraft`; the bearer token
 * check that follows is the authentication.
 *
 * @implements Query<StaticServer>
 */
final class WebhookMinecraftServerQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewSessions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return StaticServer::withoutBrandScope()->whereKey((string) $arguments[0]);
    }
}
