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
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Authorization\Query;

/**
 * One line of a room the desk moderates (spec A7.2), asked again of the
 * room's subject: a line id from another room is nothing (404).
 *
 * @implements Query<Message>
 */
final class DeskRoomMessageQuery implements Query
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
            throw new InvalidArgumentException('DeskRoomMessageQuery reads one line of exactly one room.');
        }

        if ($actor->principal === null || ! app(RoomAccess::class)->mayModerate($actor->principal, $room)) {
            throw new AuthorizationDenied('This room is not yours to moderate.');
        }

        return Message::withoutBrandScope()
            ->forBrand($room->brand_id)
            ->where('room_id', $room->id)
            ->whereKey((string) ($arguments[1] ?? ''));
    }
}
