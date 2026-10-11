<?php

declare(strict_types=1);

namespace Konventix\Community\Rooms;

use Carbon\CarbonImmutable;
use Konventix\Community\Enums\RoomTransition;
use Konventix\Community\Events\RoomStateChanged;
use Konventix\Community\Models\Room;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Platform\Modules\ModuleGate;

/**
 * Turns a change of `locked_at`, `closed_at` or `subject_closed_at` into
 * `RoomStateChanged` (spec A5, #352): one observer, so every path that moves a room's state
 * pushes it — `LockRoom`/`UnlockRoom`, `CloseRoomOnEventClosed`, and the
 * listeners that close and reopen a match room on `MatchFinished`,
 * `MatchCancelled`, `CompetitionFinished`, `CompetitionCancelled` and
 * `MatchScheduled` (they set and clear `subject_closed_at`) — without each
 * of them knowing a browser exists.
 *
 * **"Closed" is either clock.** `closed_at` is the retention clock and only
 * the event ending sets it; `subject_closed_at` says the room's own subject
 * ended. A room is closed while either is non-null, so `room.closed` is
 * pushed when the room goes from open to closed (the other clock still
 * null), `room.reopened` when it goes from closed to open (e.g.
 * `subject_closed_at` cleared while `closed_at` is null) — and nothing when
 * one clock moves while the other keeps the room closed.
 *
 * **The contract for those paths:** change the model and `save()` it
 * (`forceFill([...])->save()`, as the Actions do). A query-builder
 * `update()` raises no model event and so pushes nothing; and a path must
 * never dispatch `RoomStateChanged` itself on top, or the room hears every
 * transition twice.
 *
 * Dispatched through `PushAfterCommit` for the reason `PostMessage` gives:
 * the push must not leave before the row it describes is durable, and must
 * wait for an outer transaction too — `CloseRoomOnEventClosed` saves the
 * room inside the event's closing transaction. **It never throws into the
 * caller:** the send is `BroadcastToRoom`'s, which reports and counts a
 * failure instead of raising it, and `PushAfterCommit` wraps the dispatch as
 * well, so a Reverb outage cannot roll back or fail the close, the
 * listeners that follow a match, or the desk's lock.
 *
 * What the room refuses after the save (`notice`) is `RoomWriteState`'s
 * answer, the one every surface shares (S15-7). Registered in
 * `CommunityServiceProvider::boot()` with `Room::observe()`; not gated on
 * `community`: the state change itself is saved whatever the module says
 * (`CloseRoomOnEventClosed` must close a switched-off brand's rooms), but
 * nothing is *pushed* for a brand whose module is off, so no `room.closed`
 * goes out and no broadcast is counted for a surface that no longer exists.
 */
final class AnnounceRoomStateChanges
{
    public function updated(Room $room): void
    {
        $transitions = [];

        if ($room->wasChanged('locked_at')) {
            $transitions[] = $room->locked_at === null ? RoomTransition::Unlocked : RoomTransition::Locked;
        }

        if ($room->wasChanged(['closed_at', 'subject_closed_at'])) {
            // `getOriginal()` still holds the pre-save values inside `updated`.
            $wasClosed = $room->getOriginal('closed_at') !== null || $room->getOriginal('subject_closed_at') !== null;
            $isClosed = RoomWriteState::isClosed($room);

            if (! $wasClosed && $isClosed) {
                $transitions[] = RoomTransition::Closed;
            } elseif ($wasClosed && ! $isClosed) {
                $transitions[] = RoomTransition::Reopened;
            }
        }

        if ($transitions === [] || ! app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), $room->brand_id)) {
            return;
        }

        // What the room refuses *after* this save, whatever moved: closed,
        // then an ended subject, then locked (`RoomWriteState`).
        $notice = RoomWriteState::refusal($room)?->value;

        $at = CarbonImmutable::now()->utc()->toIso8601String();

        foreach ($transitions as $transition) {
            $changed = new RoomStateChanged(
                roomId: $room->id,
                brandId: $room->brand_id,
                transition: $transition->value,
                notice: $notice,
                at: $at,
            );

            PushAfterCommit::dispatch($changed);
        }
    }
}
