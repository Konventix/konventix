<?php

declare(strict_types=1);

namespace Konventix\Community\Rooms;

use Konventix\Community\Enums\ShoutboxRefusal;
use Konventix\Community\Models\Room;

/**
 * One answer to "what stops somebody writing in this room", for every
 * surface that has to say so — the `room.*` push (`AnnounceRoomStateChanges`,
 * which has no viewer), the heartbeat's live state and the snapshot's
 * composer state (S15-7, 0.21.0). Three places computing it three ways is
 * how a finished match room came to be pushed "closed", heartbeat as
 * writable and refused with a 422.
 *
 * **A room is closed while either clock is set** (`isClosed()`: the push
 * says `room.closed`): `closed_at` (the event ended, the retention clock) or
 * `subject_closed_at` (the match or competition itself ended, display state
 * that may be cleared again). What the room *refuses* tells them apart
 * (controller ruling, 0.21.0): `closed_at` is `room_closed`; the subject
 * ending alone is `read_only` — the wall is still there, its subject just no
 * longer takes lines, which is what a post to it is told. The order is
 * closed, then an ended subject, then locked, then a viewer who may not
 * write (controller ruling, 0.21.0: an ended subject outranks a lock — the
 * match is over whatever the desk did to the wall afterwards, and "locked"
 * would promise that unlocking helps). `$canWrite` is the *viewer's* answer from the
 * room's subject type; a caller without a viewer leaves it true and never
 * gets `ReadOnly` for that reason.
 *
 * The answer is the machine-readable `ShoutboxRefusal`; a client turns it
 * into a sentence in the reader's own language, and a PHP surface that needs
 * the sentence asks `ShoutboxWriteException` for the same case.
 */
final class RoomWriteState
{
    public static function isClosed(Room $room): bool
    {
        return $room->closed_at !== null || $room->subject_closed_at !== null;
    }

    public static function refusal(Room $room, bool $canWrite = true): ?ShoutboxRefusal
    {
        return match (true) {
            $room->closed_at !== null => ShoutboxRefusal::RoomClosed,
            $room->subject_closed_at !== null => ShoutboxRefusal::ReadOnly,
            $room->locked_at !== null => ShoutboxRefusal::RoomLocked,
            ! $canWrite => ShoutboxRefusal::ReadOnly,
            default => null,
        };
    }
}
