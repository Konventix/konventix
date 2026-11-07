<?php

declare(strict_types=1);

namespace Konventix\Community\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Authorization\Query;

/**
 * The account a desk wants to mute in a room (spec A7.2): an account
 * Community has a profile for (its read model of Identity's users), asked
 * only of somebody who moderates the room. A mistyped or invented id is
 * nothing (404) instead of an inert mute row.
 *
 * @implements Query<CommunityProfile>
 */
final class DeskRoomParticipantQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::AuthenticatedOrToken;
    }

    /**
     * @return Builder<CommunityProfile>
     */
    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $room = $arguments[0] ?? null;

        if (! $room instanceof Room) {
            throw new InvalidArgumentException('DeskRoomParticipantQuery looks up one account for exactly one room.');
        }

        if ($actor->principal === null || ! app(RoomAccess::class)->mayModerate($actor->principal, $room)) {
            throw new AuthorizationDenied('This room is not yours to moderate.');
        }

        return CommunityProfile::query()->whereKey((string) ($arguments[1] ?? ''));
    }
}
