<?php

declare(strict_types=1);

namespace Konventix\Community\Listeners;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Konventix\Community\Enums\ConnectStatus;
use Konventix\Community\Models\CommunityEventParticipation;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Models\EventPresence;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\ProfileConnection;
use Konventix\Community\Models\RoomMute;
use Konventix\Community\Models\RoomRead;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Interactions\SubjectPurger;

/**
 * #285 (spec B8; operator 2026-10-05: authored content moves). The
 * person's event participations, presence, mutes held against them,
 * member rows, chat lines and read markers move to the survivor inside the
 * merge transaction. Ungated: the event has no brand, and the rows exist
 * whether or not a brand still runs Community. Moderator columns
 * (`deleted_by_user_id`, `locked_by_user_id`, `muted_by_user_id`,
 * `hidden_by_user_id`) stay. Comments, likes and reports live in
 * Platform's interactions since 2026-10-03 and move there. Chat lines
 * without an author (system and game lines) are not the person's and stay.
 *
 * Merge listeners write their module's primary tables directly (R8-D6): the
 * merge is a data move inside one transaction, not a domain action, so it
 * dispatches no events and goes through no action class.
 *
 * Unique per person: presence per event and read marker per room keep the
 * survivor's row (a read marker keeps the newer message id — ULIDs sort
 * by time); a member row per brand keeps the survivor's and takes over the
 * closed account's avatar/banner URL where the survivor has none, the
 * projection twin of Identity's membership rule. A profile block (`hidden_*`,
 * #110) on the closed account's row carries onto the survivor's row when the
 * survivor has none — a merge must not lift a moderator's block — and the
 * survivor's own block always wins.
 *
 * Mutes are a log without uniqueness (`RoomMute`): every mute moves, so one
 * still in force is never lost to the merge — `strongestInForce()` picks the
 * strongest — and a room both accounts were muted in is flagged.
 *
 * Connections (#655) follow the person. The pair is unique per brand, so a
 * connection between the two merging accounts themselves is dropped (nobody
 * connects with themselves), and when the survivor already has a row with the
 * same third person the stronger one stays (blocked over accepted over
 * pending over declined over withdrawn; a tie keeps the survivor's).
 *
 * The closed account's profile row is deleted, its wall purged with it
 * exactly as on erasure (`CommunityGdprHandler::delete()`), so
 * `/u/{old username}` answers 404. A later replay of the closed account's
 * profile would recreate the row, but no member row remains for it, so the
 * page still answers 404 (`ProfileAccess` requires one on the brand).
 */
final class MoveCommunityDataOnAccountsMerged
{
    private const string MODULE = 'community';

    private const string KEPT = "Kept the surviving account's entry; the closed account's duplicate was removed.";

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);
        $from = $event->mergedUserId;
        $to = $event->survivingUserId;

        $this->carryDoorState($from, $to);
        $this->moveUnique(EventPresence::withoutBrandScope(), 'event_id', 'Event presence', 'Presence at an event', $from, $to, $report);
        $this->moveMembers($from, $to, $report);
        $this->moveReadMarkers($from, $to, $report);

        $this->moveParticipations($from, $to, $report);
        $this->moveMutes($from, $to, $report);
        $this->moveConnections($from, $to, $report);
        $report->record(self::MODULE, 'Chat lines', Message::withoutBrandScope()->where('author_user_id', $from)->update(['author_user_id' => $to]));

        if (CommunityProfile::query()->whereKey($from)->exists()) {
            app(SubjectPurger::class)->purge('community', 'profile', [$from]);
            CommunityProfile::query()->whereKey($from)->delete();

            $report->conflict(self::MODULE, 'Profile page of the closed account', 'Removed together with its wall; the person keeps their profile on this account.');
        }
    }

    /**
     * Participations have no unique key (a person can take part more than
     * once), so every row moves; an event both accounts took part in is
     * reported afterwards as a double participation (#432).
     */
    private function moveParticipations(string $from, string $to, AccountMergeReport $report): void
    {
        $eventIds = CommunityEventParticipation::withoutBrandScope()->where('user_id', $from)->distinct()->pluck('event_id')->all();

        $report->record(self::MODULE, 'Event participations', CommunityEventParticipation::withoutBrandScope()->where('user_id', $from)->update(['user_id' => $to]));

        if ($eventIds === []) {
            return;
        }

        $doubled = CommunityEventParticipation::withoutBrandScope()
            ->where('user_id', $to)
            ->whereIn('event_id', $eventIds)
            ->groupBy('event_id')
            ->havingRaw('count(*) > 1')
            ->pluck('event_id');

        foreach ($doubled as $unused) {
            $report->conflict(self::MODULE, 'Participation in the same event', 'Both participations were kept; the person now has two for this event.');
        }
    }

    /**
     * Presence for an event both accounts have (R1 keeps the survivor's row)
     * must not lose the door: a closed account that was checked in makes the
     * survivor's row checked in, with that row's direction and `updated_at`
     * (the only clock the table has). A survivor already checked in keeps its
     * own state.
     */
    private function carryDoorState(string $from, string $to): void
    {
        $closedIn = EventPresence::withoutBrandScope()->where('user_id', $from)->where('checked_in', true)->get();

        foreach ($closedIn as $closed) {
            EventPresence::withoutBrandScope()
                ->where('user_id', $to)
                ->where('event_id', $closed->event_id)
                ->where('checked_in', false)
                ->update([
                    'checked_in' => true,
                    'last_direction' => $closed->last_direction,
                    'updated_at' => $closed->updated_at,
                ]);
        }
    }

    /**
     * @param  Builder<EventPresence>  $query
     */
    private function moveUnique(Builder $query, string $scope, string $label, string $conflict, string $from, string $to, AccountMergeReport $report): void
    {
        $shared = (clone $query)->where('user_id', $to)->pluck($scope)->all();
        $dropped = (clone $query)->where('user_id', $from)->whereIn($scope, $shared)->delete();

        for ($i = 0; $i < $dropped; $i++) {
            $report->conflict(self::MODULE, $conflict, self::KEPT);
        }

        $report->record(self::MODULE, $label, (clone $query)->where('user_id', $from)->update(['user_id' => $to]));
    }

    private function moveMembers(string $from, string $to, AccountMergeReport $report): void
    {
        $kept = CommunityMember::withoutBrandScope()->where('user_id', $to)->get()->keyBy('brand_id');
        $moved = 0;

        foreach (CommunityMember::withoutBrandScope()->where('user_id', $from)->get() as $closed) {
            $survivor = $kept->get($closed->brand_id);

            if ($survivor === null) {
                $closed->forceFill(['user_id' => $to])->save();
                $moved++;

                continue;
            }

            $survivor->forceFill([
                'avatar_url' => $survivor->avatar_url ?? $closed->avatar_url,
                'banner_url' => $survivor->banner_url ?? $closed->banner_url,
            ]);

            $carriesBlock = $closed->isHidden() && ! $survivor->isHidden();

            if ($carriesBlock) {
                $survivor->forceFill([
                    'hidden_at' => $closed->hidden_at,
                    'hidden_by_user_id' => $closed->hidden_by_user_id,
                    'hidden_reason' => $closed->hidden_reason,
                ]);
            }

            $survivor->save();
            $closed->delete();

            $report->conflict(self::MODULE, 'Community membership on the same brand', self::KEPT);

            if ($carriesBlock) {
                $report->conflict(self::MODULE, 'Profile block carried over', "The closed account's profile block now applies to the surviving account.");
            }
        }

        $report->record(self::MODULE, 'Community memberships', $moved);
    }

    /**
     * Read markers (`Models\RoomRead`): one per room and person; the newer
     * message id wins (ULIDs sort by time).
     */
    private function moveReadMarkers(string $from, string $to, AccountMergeReport $report): void
    {
        $kept = RoomRead::withoutBrandScope()->where('user_id', $to)->pluck('last_read_message_id', 'room_id');

        foreach (RoomRead::withoutBrandScope()->where('user_id', $from)->get() as $closed) {
            $survivorMarker = $kept[$closed->room_id] ?? null;

            if ($survivorMarker === null) {
                continue;
            }

            if (strcmp($closed->last_read_message_id, $survivorMarker) > 0) {
                RoomRead::withoutBrandScope()
                    ->where('room_id', $closed->room_id)
                    ->where('user_id', $to)
                    ->update(['last_read_message_id' => $closed->last_read_message_id, 'updated_at' => now()]);
            }

            $closed->delete();

            $report->conflict(self::MODULE, 'Read marker in the same room', 'Kept the newer of the two read markers.');
        }

        $report->record(self::MODULE, 'Read markers', RoomRead::withoutBrandScope()->where('user_id', $from)->update(['user_id' => $to]));
    }

    private function moveMutes(string $from, string $to, AccountMergeReport $report): void
    {
        $shared = RoomMute::withoutBrandScope()
            ->where('user_id', $from)
            ->whereIn('room_id', RoomMute::withoutBrandScope()->where('user_id', $to)->select('room_id'))
            ->distinct()
            ->count('room_id');

        for ($i = 0; $i < $shared; $i++) {
            $report->conflict(self::MODULE, 'Mute in the same room', 'Both mutes were kept; the stronger one applies.');
        }

        $report->record(self::MODULE, 'Room mutes', RoomMute::withoutBrandScope()->where('user_id', $from)->update(['user_id' => $to]));
    }

    /**
     * @see self::class for the rule; each pair keeps one row.
     */
    private function moveConnections(string $from, string $to, AccountMergeReport $report): void
    {
        $moved = 0;

        foreach (ProfileConnection::withoutBrandScope()->involving($from)->get() as $closed) {
            $other = $closed->otherUserId($from);

            if ($other === $to) {
                $closed->delete();
                $report->conflict(self::MODULE, 'Connection between the two merged accounts', 'Removed: a person cannot be connected with themselves.');

                continue;
            }

            $survivor = ProfileConnection::withoutBrandScope()->forBrand($closed->brand_id)->between($to, $other)->first();

            if ($survivor instanceof ProfileConnection) {
                if ($this->rank($closed) <= $this->rank($survivor)) {
                    $closed->delete();
                    $report->conflict(self::MODULE, 'Connection with the same person', self::KEPT);

                    continue;
                }

                $report->conflict(self::MODULE, 'Connection with the same person', "Kept the stronger of the two; the closed account's connection replaced the surviving account's.");
            }

            // The delete frees the pair's unique slot for the save: both or neither.
            DB::transaction(function () use ($closed, $survivor, $from, $to): void {
                if ($survivor instanceof ProfileConnection) {
                    $survivor->delete();
                }

                $closed->forceFill([
                    'requester_id' => $closed->requester_id === $from ? $to : $closed->requester_id,
                    'addressee_id' => $closed->addressee_id === $from ? $to : $closed->addressee_id,
                    'blocked_by_user_id' => $closed->blocked_by_user_id === $from ? $to : $closed->blocked_by_user_id,
                ])->save();
            });
            $moved++;
        }

        $report->record(self::MODULE, 'Connections', $moved);
    }

    private function rank(ProfileConnection $connection): int
    {
        return match ($connection->status) {
            ConnectStatus::Blocked => 4,
            ConnectStatus::Accepted => 3,
            ConnectStatus::Pending => 2,
            ConnectStatus::Declined => 1,
            ConnectStatus::Withdrawn => 0,
        };
    }
}
