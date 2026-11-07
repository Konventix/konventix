<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\Community\Actions\Concerns\AuthorizesRoomModeration;
use Konventix\Community\Events\CommunityActionRecorded;
use Konventix\Community\Events\MuteChanged;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomMute;
use Konventix\Community\Rooms\PushAfterCommit;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Lifts every mute a person is still serving in one room (spec §6,
 * D-COM-08; ADR-0015).
 *
 * **It expires the rows rather than deleting them.** `community_room_mutes`
 * is a log — "this person was silenced for this reason at this time" is a
 * moderation fact the desk may need to read back, and deleting it would
 * make an event's history depend on whether somebody was let off early.
 * Setting `expires_at` to now is exactly what `PostMessage`'s gate asks
 * about, so the effect is immediate.
 *
 * **Every** mute in force, not just the newest: a person can carry an
 * indefinite mute under a timed one, and lifting only the row the console
 * happened to show would leave them silenced with nothing on screen to
 * explain it.
 *
 * Returns how many rows were lifted, so a console can say "nothing to
 * lift" rather than claim an act that did not happen.
 */
final class UnmuteParticipant implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AuthorizesRoomModeration;

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->moderates($actor, $arguments[0] ?? null, null);
    }

    public function handle(Room $room, string $userId): int
    {
        $now = CarbonImmutable::now()->utc();

        $lifted = DB::transaction(fn (): int => RoomMute::withoutBrandScope()
            // Explicit brand rather than the ambient scope: the console
            // runs on the operator admin host, where `BrandScope` hardens
            // every query to zero rows (ADR-0029) and an unlifted mute
            // would look exactly like a successful unmute.
            ->where('brand_id', $room->brand_id)
            ->where('room_id', $room->id)
            ->where('user_id', $userId)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->update(['expires_at' => $now]));

        // Nothing lifted, nothing to tell the person: a double click on
        // "Lift mute" must not wake their browser twice.
        if ($lifted > 0) {
            AfterCommit::dispatch(new CommunityActionRecorded('community.participant-unmuted', $userId, $room->brand_id, ['room_id' => $room->id]));

            $changed = new MuteChanged(
                roomId: $room->id,
                brandId: $room->brand_id,
                userId: $userId,
                changedAt: $now->toIso8601String(),
            );

            PushAfterCommit::dispatch($changed);
        }

        return $lifted;
    }
}
