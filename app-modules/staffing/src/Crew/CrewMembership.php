<?php

declare(strict_types=1);

namespace Konventix\Staffing\Crew;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Staffing\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Events\CrewMemberAdded;
use Konventix\Staffing\Events\CrewMemberRemoved;
use Konventix\Staffing\Events\CrewSeatRevoked;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;

/**
 * Keeps the crew list and the shifts in step (#661, D-CRW-02): the one place
 * that decides "this person is crew of this event" from active assignments, and
 * the one place that announces a person joining or leaving.
 *
 * A person is crew when a lead put them on the list **or** when they hold an
 * active (accepted) assignment on a shift of the event. The shift
 * half is *derived*: {@see self::reconcile()} recomputes it from the assignments
 * every time one changes, so it is idempotent and cannot drift: the same call
 * twice changes nothing and announces nothing.
 *
 * - With an active assignment: the row exists (created if missing) and holds a
 *   cell for the team of every shift they are on.
 * - Without one and not added by hand: the row goes, its cells with it, and
 *   `CrewMemberRemoved` follows the commit.
 * - Without one but added by hand: the row stays; only the cells a shift made
 *   go.
 *
 * Called from inside an Action's transaction; the announcements are handed to
 * `DB::afterCommit()`, so a rolled-back act (or a dry run) tells nobody.
 */
final class CrewMembership
{
    use AnnouncesAfterCommit;

    /**
     * The one assignment state that makes a person crew. `Completed` does not:
     * nothing sets it today, and `RemoveCrewMember` and the account merge only
     * deal with live (offered, accepted) assignments, so counting it would let
     * `reconcile()` bring a removed person back from a finished shift. The
     * event audience still counts completed shifts for itself
     * (`StaffingEventAudience`: crew keep seeing the gallery).
     */
    public const array ACTIVE = [AssignmentState::Accepted];

    /**
     * Recomputes the shift-derived part of one person's crew membership.
     *
     * `$announce` false is for the backfill of events that are over: the list
     * row is written, but nothing is sent, so no ticket is issued for them.
     */
    public function reconcile(string $brandId, string $eventId, string $userId, bool $announce = true): void
    {
        // Lock first, then read: a person's assignments are read only once
        // this transaction holds the person's lock, so a commit that lands
        // between the read and the write cannot be undone from a stale list.
        $this->lockPerson($brandId, $eventId, $userId);

        $teamIds = Assignment::withoutBrandScope()
            ->join('shifts', 'shifts.id', '=', 'assignments.shift_id')
            ->where('assignments.brand_id', $brandId)
            ->where('assignments.user_id', $userId)
            ->where('shifts.event_id', $eventId)
            ->whereIn('assignments.state', array_map(static fn (AssignmentState $state): string => $state->value, self::ACTIVE))
            ->distinct()
            ->pluck('shifts.team_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        $member = $this->find($brandId, $eventId, $userId, lock: true);

        if ($teamIds === []) {
            if ($member === null) {
                // No row to drop, but the person may hold a crew ticket from
                // before the list existed: say so, Admission's answer to a
                // person without a ticket is to do nothing.
                if ($announce) {
                    $this->announceRemoved(null, $brandId, $eventId, $userId);
                }

                return;
            }

            if ($member->added_manually) {
                CrewTeamMembership::withoutBrandScope()->where('crew_member_id', $member->id)->where('from_shift', true)->delete();

                return;
            }

            $member->delete();

            if ($announce) {
                $this->announceRemoved($member->id, $brandId, $eventId, $userId);
                $this->announceSeatRevoked($member);
            }

            return;
        }

        $member ??= $this->create($brandId, $eventId, $userId, manual: false, addedBy: null, announce: $announce);

        foreach ($teamIds as $teamId) {
            DB::table('crew_team_memberships')->insertOrIgnore([
                'id' => (string) Str::ulid(),
                'brand_id' => $brandId,
                'crew_member_id' => $member->id,
                'team_id' => $teamId,
                'function' => null,
                'from_shift' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        CrewTeamMembership::withoutBrandScope()
            ->where('crew_member_id', $member->id)
            ->where('from_shift', true)
            ->whereNotIn('team_id', $teamIds)
            ->delete();
    }

    /**
     * Serialises everything that decides about one person's crew row at an
     * event for the rest of the surrounding transaction. There may be no row
     * to lock yet (the person's first shift), so the lock is an advisory one
     * on the person and event, as Admission's `CollapseCrewAdmissions::lockPerson()`
     * does for the ticket; it is also taken before the row, never after, so
     * two paths cannot wait on each other in opposite orders.
     */
    private function lockPerson(string $brandId, string $eventId, string $userId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['crew-member:'.$brandId.':'.$eventId.':'.$userId]);
    }

    /**
     * Puts a person on the list by hand; one who is on it already (by shift)
     * becomes a manual member, so ending their shifts no longer removes them.
     *
     * @return array{0: CrewMember, 1: bool} the row and whether it is new
     */
    public function addManually(string $brandId, string $eventId, string $userId, ?string $addedBy): array
    {
        $this->lockPerson($brandId, $eventId, $userId);
        $member = $this->find($brandId, $eventId, $userId, lock: true);

        if ($member === null) {
            return [$this->create($brandId, $eventId, $userId, manual: true, addedBy: $addedBy), true];
        }

        if (! $member->added_manually) {
            $member->forceFill(['added_manually' => true, 'added_by_user_id' => $addedBy])->save();
        }

        return [$member, false];
    }

    /**
     * Takes a person off the list altogether and announces it.
     */
    public function remove(CrewMember $member): void
    {
        $member->delete();
        $this->announceRemoved($member->id, $member->brand_id, $member->event_id, $member->user_id);
        $this->announceSeatRevoked($member);
    }

    public function find(string $brandId, string $eventId, string $userId, bool $lock = false): ?CrewMember
    {
        return CrewMember::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->where('user_id', $userId)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    /**
     * `insertOrIgnore` and read back, so two workers adding the same person
     * meet at the unique index without aborting a surrounding transaction;
     * only the one whose insert landed announces.
     */
    private function create(string $brandId, string $eventId, string $userId, bool $manual, ?string $addedBy, bool $announce = true): CrewMember
    {
        $inserted = DB::table('crew_members')->insertOrIgnore([
            'id' => (string) Str::ulid(),
            'brand_id' => $brandId,
            'event_id' => $eventId,
            'user_id' => $userId,
            'added_manually' => $manual,
            'added_by_user_id' => $addedBy,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $member = $this->find($brandId, $eventId, $userId) ?? throw new \LogicException('The crew member row is missing after its insert.');

        if ($inserted === 1 && $announce) {
            $this->announceAdded($member);
        }

        return $member;
    }

    /**
     * Says again that a person is crew, for the backfill, which resumes after
     * an interruption and must reach Admission for rows that already exist:
     * Admission's answer to a person who has their ticket is to do nothing.
     */
    public function announceAdded(CrewMember $member): void
    {
        $this->announce(new CrewMemberAdded(
            crewMemberId: $member->id,
            eventId: $member->event_id,
            brandId: $member->brand_id,
            userId: $member->user_id,
            addedAt: now()->toIso8601String(),
        ));
    }

    /**
     * A person who leaves the crew takes their seat with them (#803): said
     * only when they had one, so Registration cancels the free registration
     * that carried it.
     */
    private function announceSeatRevoked(CrewMember $member): void
    {
        if ($member->seat_resource_type_id === null) {
            return;
        }

        $this->announce(new CrewSeatRevoked(brandId: $member->brand_id, eventId: $member->event_id, userId: $member->user_id));
    }

    private function announceRemoved(?string $crewMemberId, string $brandId, string $eventId, string $userId): void
    {
        $this->announce(new CrewMemberRemoved(
            crewMemberId: $crewMemberId,
            eventId: $eventId,
            brandId: $brandId,
            userId: $userId,
            removedAt: now()->toIso8601String(),
        ));
    }
}
