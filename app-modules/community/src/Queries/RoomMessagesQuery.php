<?php

declare(strict_types=1);

namespace Konventix\Community\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Authorization\Query;

/**
 * One room's lines for a reader (spec D2): `Authenticated`, and the room's
 * own rule in `for()`. A refusal is `AuthorizationDenied`, which every
 * participant surface answers with 404. The caller pages and presents
 * (`WallReader`); this only decides whose lines may be read at all.
 *
 * @implements Query<Message>
 */
final class RoomMessagesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::AuthenticatedOrToken;
    }

    /**
     * @return Builder<Message>
     */
    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $room = $arguments[0] ?? null;

        if (! $room instanceof Room) {
            throw new InvalidArgumentException('RoomMessagesQuery reads exactly one room.');
        }

        if ($actor->type !== ActorType::System
            && ($actor->principal === null || ! app(RoomAccess::class)->mayRead($actor->principal, $room))) {
            throw new AuthorizationDenied('This room is not readable for this person.');
        }

        return Message::withoutBrandScope()->forBrand($room->brand_id)->where('room_id', $room->id);
    }
}
