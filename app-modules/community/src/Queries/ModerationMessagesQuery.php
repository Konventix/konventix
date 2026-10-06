<?php

declare(strict_types=1);

namespace Konventix\Community\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Konventix\Community\Enums\Permission;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The lines of one room as the console desk acts on them — removed ones too.
 *
 * @implements Query<Message>
 */
final class ModerationMessagesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ModerateCommunity;
    }

    /**
     * @return Builder<Message>
     */
    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $room = $arguments[0] ?? null;

        if (! $room instanceof Room) {
            throw new InvalidArgumentException('ModerationMessagesQuery reads exactly one room.');
        }

        return Message::withoutBrandScope()->forBrand($room->brand_id)->where('room_id', $room->id);
    }
}
