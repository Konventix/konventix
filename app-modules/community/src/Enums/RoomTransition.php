<?php

declare(strict_types=1);

namespace Konventix\Community\Enums;

/**
 * What happened to a room's writability, as the room channel names it:
 * `room.locked`, `room.unlocked`, `room.closed`, `room.reopened`.
 *
 * `Locked`/`Unlocked` are the desk's reversible lock (`LockRoom`,
 * `UnlockRoom`). `Closed`/`Reopened` are the room becoming, or ceasing to
 * be, closed: `closed_at` (the event concluding, `CloseRoomOnEventClosed`)
 * or `subject_closed_at` (a match finishing or being cancelled, a
 * competition finishing or being cancelled; cleared when the match is
 * scheduled again, spec A3.4) — either one makes the room closed.
 */
enum RoomTransition: string
{
    case Locked = 'locked';
    case Unlocked = 'unlocked';
    case Closed = 'closed';
    case Reopened = 'reopened';
}
