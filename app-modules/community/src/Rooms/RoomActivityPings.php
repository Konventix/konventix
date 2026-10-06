<?php

declare(strict_types=1);

namespace Konventix\Community\Rooms;

use Konventix\Community\Events\RoomActivityPinged;
use Konventix\Community\Models\Room;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * The one place a stored line is announced to the desk (spec A7.2): called
 * by `PostMessage`, `RecordGameLine` and `RecordSystemLine` once a line is
 * stored. Sent after the outermost commit and never throwing into the
 * caller, through `PushAfterCommit` — a Reverb outage or a broken listener
 * must not fail a participant's post.
 */
final class RoomActivityPings
{
    public function afterStored(Room $room): void
    {
        if (! in_array($room->subject_type, [RoomSubjectKind::Competition, RoomSubjectKind::MatchRoom], true)) {
            return;
        }

        PushAfterCommit::dispatch(new RoomActivityPinged(
            roomId: $room->id,
            brandId: $room->brand_id,
            kind: $room->subject_type->value,
            subjectId: $room->subject_id,
            at: now()->toIso8601String(),
        ));
    }
}
