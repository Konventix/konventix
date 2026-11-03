<?php

declare(strict_types=1);

namespace Konventix\Community\Console;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomMute;
use Konventix\Community\Models\RoomRead;
use Konventix\Platform\Interactions\SubjectPurger;
use Konventix\Platform\Rooms\RoomSubjectRegistry;
use Throwable;

/**
 * The chat rooms' retention clock (design §7, D-COM-05, spec A7.4): a room's
 * lines, mutes, reports and read markers are deleted once its **own kind's
 * days** have passed since it closed — per kind, from the subject's
 * `describe()->retentionDays` (event 30, competition 30, match 90). The room
 * row survives as a tombstone, so a link to the room does not 404 into
 * nothing — it opens onto an empty, closed room.
 *
 * `closed_at` is set by `CloseRoomOnEventClosed` from the event's own
 * conclusion or cancellation instant; this command only reads it. A room is
 * due once `closed_at <= now - its days`, so a shoutbox closed at 20:00 on
 * 18 October is swept by the first run at or after 20:00 on 17 November.
 *
 * **Across every brand, and not gated on `community`.** This is a
 * retention obligation on rows that exist, not a feature a brand uses:
 * switching the module off must not freeze a closed room's personal data
 * past its clock. Brand-owned models are therefore read with
 * `withoutBrandScope()` — the scheduler resolves no brand, and `BrandScope`
 * would otherwise harden to nothing.
 *
 * The interactions on the messages (their reports, ADR-0076) go first, then
 * the messages, then mutes and read markers, one room per transaction, through Platform's
 * `SubjectPurger`. A room already swept has nothing left to delete, so a
 * second run — or an overlapping one, which `withoutOverlapping()` in
 * `CommunityServiceProvider::registerSchedule()` prevents regardless —
 * changes nothing.
 *
 * Named `community:sweep-rooms` since 0.21.0; the 0.9.0 name
 * `community:sweep-shoutbox` stays as an alias for one release.
 */
final class SweepExpiredRoomsCommand extends Command
{
    /**
     * D-COM-05: the event shoutbox's clock and the shortest of the three
     * (spec A7.4: event 30, competition 30, match 90). Rooms are looked at
     * from this age on; each kind's own days decide. Public so the
     * provider's docblock, the tests and the operations runbook all name
     * one number.
     */
    public const int RETENTION_DAYS = 30;

    /**
     * A kind nobody registers any more, or a subject its module cannot
     * describe, keeps its lines for the longest clock the kinds use —
     * never shorter than its own would have been.
     */
    public const int FALLBACK_RETENTION_DAYS = 90;

    protected $signature = 'community:sweep-rooms';

    /** The 0.9.0 name, kept for one release (0.21.0 contract). */
    protected $aliases = ['community:sweep-shoutbox'];

    protected $description = 'Delete the lines, mutes, reports and read markers of chat rooms past their retention after the event closed.';

    public function handle(): int
    {
        $now = CarbonImmutable::now()->utc();

        $swept = 0;
        $messages = 0;

        foreach ($this->candidates($now->subDays(self::RETENTION_DAYS)) as $room) {
            if ($room->closed_at === null || $room->closed_at->greaterThan($now->subDays($this->retentionDaysOf($room)))) {
                continue;
            }

            $messages += DB::transaction(function () use ($room): int {
                $messageIds = array_values(array_map(strval(...), Message::withoutBrandScope()->where('room_id', $room->id)->pluck('id')->all()));

                app(SubjectPurger::class)->purge('community', 'message', $messageIds);
                $deleted = Message::withoutBrandScope()->where('room_id', $room->id)->delete();
                RoomMute::withoutBrandScope()->where('room_id', $room->id)->delete();
                RoomRead::withoutBrandScope()->where('room_id', $room->id)->delete();

                // The lock note is a moderator's free text and the locker an
                // account: neither outlives the lines (#324). All three
                // lock columns together — no CHECK ties them.
                Room::withoutBrandScope()->whereKey($room->id)->update([
                    'locked_at' => null,
                    'locked_by_user_id' => null,
                    'locked_reason' => null,
                ]);

                return $deleted;
            });

            $swept++;
        }

        // S15-2: the 0.9.0 wording stays, the tests and runbook quote it.
        $this->info("Swept {$swept} shoutbox room(s), {$messages} message(s) deleted.");

        return self::SUCCESS;
    }

    private function retentionDaysOf(Room $room): int
    {
        $type = app(RoomSubjectRegistry::class)->find($room->subject_type);

        if ($type === null) {
            return self::FALLBACK_RETENTION_DAYS;
        }

        try {
            return $type->describe($room->subject_id)->retentionDays;
        } catch (Throwable) {
            // The id only, never text: the room's lines are personal data.
            Log::warning('community.room.describe_failed', ['room_id' => $room->id]);

            return self::FALLBACK_RETENTION_DAYS;
        }
    }

    /**
     * Closed rooms at least the shortest clock old that still hold
     * something. Tombstones already swept are skipped by the `whereIn`s, so
     * the run's cost follows what is left to delete rather than every room
     * ever closed.
     *
     * @return Collection<int, Room>
     */
    private function candidates(CarbonInterface $cutoff): Collection
    {
        return Room::withoutBrandScope()
            ->whereNotNull('closed_at')
            ->where('closed_at', '<=', $cutoff)
            ->where(fn ($query) => $query
                ->whereIn('id', Message::withoutBrandScope()->select('room_id'))
                ->orWhereIn('id', RoomMute::withoutBrandScope()->select('room_id'))
                ->orWhereIn('id', RoomRead::withoutBrandScope()->select('room_id'))
                ->orWhereNotNull('locked_by_user_id')
                ->orWhereNotNull('locked_reason'))
            ->orderBy('id')
            ->get();
    }
}
