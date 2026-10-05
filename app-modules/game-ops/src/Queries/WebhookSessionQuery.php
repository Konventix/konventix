<?php

declare(strict_types=1);

namespace Konventix\GameOps\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The session a handler webhook names (first argument: its ULID), read
 * without the brand scope: the webhook arrives on an in-cluster host where
 * no brand resolves (spec §8.2). Run as `game-ops:webhook-tmt2`; the token
 * check that follows is the authentication.
 *
 * @implements Query<MatchSession>
 */
final class WebhookSessionQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewSessions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return MatchSession::withoutBrandScope()->whereKey((string) $arguments[0]);
    }
}
