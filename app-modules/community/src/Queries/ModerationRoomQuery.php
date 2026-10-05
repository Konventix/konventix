<?php

declare(strict_types=1);

namespace Konventix\Community\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Community\Enums\Permission;
use Konventix\Community\Enums\RoomSubject;
use Konventix\Community\Models\Room;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The console desk's room for one event (design §8). Escapes `BrandScope`
 * because the admin host resolves no brand (ADR-0029); the controller still
 * checks the console scope and the module gate on the row it gets.
 *
 * @implements Query<Room>
 */
final class ModerationRoomQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ModerateCommunity;
    }

    /**
     * @return Builder<Room>
     */
    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Room::withoutBrandScope()
            ->where('subject_type', RoomSubject::Event)
            ->where('subject_id', (string) ($arguments[0] ?? ''));
    }
}
