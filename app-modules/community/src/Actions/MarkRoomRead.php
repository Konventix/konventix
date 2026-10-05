<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Moves a person's read marker to a line they have seen (spec A7.1). A
 * participant operation (spec D2): in their own name, in a room they may
 * read. Monotonic in one statement — ULIDs order by time, so "newer" is
 * "greater" — so two tabs racing can never pull it backwards. A line of
 * another room is ignored rather than refused: the client only ever sends
 * ids it drew from this room, and a stale one is harmless.
 */
final class MarkRoomRead implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        [$room, $userId] = $arguments + [null, null];

        return $room instanceof Room
            && $actor->principal !== null
            && $userId === $actor->id
            && app(RoomAccess::class)->mayRead($actor->principal, $room);
    }

    public function handle(Room $room, string $userId, string $messageId): void
    {
        $inRoom = Message::withoutBrandScope()
            ->forBrand($room->brand_id)
            ->where('room_id', $room->id)
            ->whereKey($messageId)
            ->exists();

        if (! $inRoom) {
            return;
        }

        DB::statement(
            'insert into community_room_reads (id, brand_id, room_id, user_id, last_read_message_id, updated_at)
             values (?, ?, ?, ?, ?, ?)
             on conflict (room_id, user_id) do update
                set last_read_message_id = excluded.last_read_message_id, updated_at = excluded.updated_at
                where community_room_reads.last_read_message_id < excluded.last_read_message_id',
            [(string) Str::ulid(), $room->brand_id, $room->id, $userId, $messageId, CarbonImmutable::now()->utc()],
        );
    }
}
