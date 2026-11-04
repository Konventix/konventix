<?php

declare(strict_types=1);

namespace Konventix\Community\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Community\Models\ProfileConnection;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The signed-in person's own connection rows on this brand (#655), in any
 * state, with both profiles. With a second argument, only the row shared with
 * that person (the profile page's button). Ownership is the query: a row that
 * is not yours is simply not there, which the controllers answer with a 404.
 *
 * @implements Query<ProfileConnection>
 */
final class ConnectionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * @return Builder<ProfileConnection>
     */
    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $query = ProfileConnection::query()
            ->involving($actor->id)
            ->with(['requester.member', 'addressee.member']);

        $other = $arguments[0] ?? null;

        return is_string($other) ? $query->between($actor->id, $other) : $query;
    }
}
