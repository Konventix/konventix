<?php

declare(strict_types=1);

namespace Konventix\Staffing\Gdpr;

use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Staffing\Listeners\ForgetCrewSectionCache;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\StafferProfile;

/**
 * Staffing's contribution to GDPR export and deletion.
 *
 * Export is the substantive half: someone asking what an operator knows about
 * them is entitled to see the shifts they worked, the assignments they handed
 * out to others as a lead, and the profile Staffing projected of them (design
 * §6). Deletion scrubs the projected profile (unlisted, no handle, the
 * tombstone's display name, a blank address), drops the per-brand
 * memberships with their avatars, and forgets the cached public crew
 * sections the person appeared on. It does this itself because nothing is
 * replayed: Identity's erasure emits `UserAnonymized` only, never a profile
 * update, and leaves each read model's owner to scrub its own copy.
 *
 * The crew list rows (#661) stay for the same reason, without the free-text
 * function. `crew_members.added_by_user_id` is an actor column like
 * `assignments.assigned_by_user_id`: exported for the lead who added somebody
 * (and shown to the person added), left on erasure as a reference to
 * Identity's tombstone. The assignments stay: an assignment holds a `user_id` and a state, and
 * that ULID is a reference to Identity's tombstone rather than personal data
 * of its own (Round 6 D-BATCH). Deleting the rows would erase the crew
 * roster of an event that already happened.
 *
 * Registered unconditionally like every other module hook (ADR-0003), even
 * though Staffing is Pennant-gated: whether a brand runs the module today has
 * no bearing on whether rows it wrote yesterday must appear in an export.
 */
final class StaffingGdprHandler implements GdprHandler
{
    public function module(): string
    {
        return 'staffing';
    }

    public function exportFor(SubjectRef $subject): array
    {
        if (! $subject->isAccountBacked()) {
            return [];
        }

        $subjectId = $subject->userId;

        $profile = StafferProfile::query()->find($subjectId);

        return [
            'profile' => $profile === null ? null : [
                'display_name' => $profile->display_name,
                'username' => $profile->username,
                'email' => $profile->email,
                'listed' => $profile->listed,
            ],
            'assignments' => Assignment::withoutBrandScope()
                ->where('user_id', $subjectId)
                ->orderBy('created_at')
                ->get()
                ->map(fn (Assignment $assignment): array => [
                    'id' => $assignment->id,
                    'shift_id' => $assignment->shift_id,
                    'shift_role_id' => $assignment->shift_role_id,
                    'state' => $assignment->state->value,
                    'offered_at' => $assignment->offered_at?->toIso8601String(),
                    'responded_at' => $assignment->responded_at?->toIso8601String(),
                ])
                ->all(),
            // The crew list (#661): the events this person is crew of, and in
            // which team they were put with what function.
            'crew_list' => CrewMember::withoutBrandScope()
                ->where('user_id', $subjectId)
                ->orderBy('created_at')
                ->get()
                ->map(fn (CrewMember $member): array => [
                    'id' => $member->id,
                    'event_id' => $member->event_id,
                    'added_manually' => $member->added_manually,
                    'added_by_user_id' => $member->added_by_user_id,
                    'added_at' => $member->created_at?->toIso8601String(),
                    'teams' => CrewTeamMembership::withoutBrandScope()
                        ->where('crew_member_id', $member->id)
                        ->orderBy('created_at')
                        ->get()
                        ->map(fn (CrewTeamMembership $cell): array => ['team_id' => $cell->team_id, 'function' => $cell->function])
                        ->all(),
                ])
                ->all(),
            // The people this person, as a lead, put on a crew list
            // (`added_by_user_id`, #661), the way `assigned_by_user_id` is
            // exported below.
            'crew_added' => CrewMember::withoutBrandScope()
                ->where('added_by_user_id', $subjectId)
                ->where('user_id', '!=', $subjectId)
                ->orderBy('created_at')
                ->get()
                ->map(fn (CrewMember $member): array => [
                    'id' => $member->id,
                    'event_id' => $member->event_id,
                    'user_id' => $member->user_id,
                    'added_by_user_id' => $member->added_by_user_id,
                    'added_at' => $member->created_at?->toIso8601String(),
                ])
                ->all(),
            // The assignments this person, as a lead, put somebody else on.
            'assignments_made' => Assignment::withoutBrandScope()
                ->where('assigned_by_user_id', $subjectId)
                ->where('user_id', '!=', $subjectId)
                ->orderBy('created_at')
                ->get()
                ->map(fn (Assignment $assignment): array => [
                    'id' => $assignment->id,
                    'shift_id' => $assignment->shift_id,
                    'shift_role_id' => $assignment->shift_role_id,
                    'assigned_by_user_id' => $assignment->assigned_by_user_id,
                    'state' => $assignment->state->value,
                    'offered_at' => $assignment->offered_at?->toIso8601String(),
                ])
                ->all(),
        ];
    }

    public function delete(SubjectRef $subject, DeletionMode $mode): void
    {
        if (! $subject->isAccountBacked()) {
            return;
        }

        // `email` is NOT NULL (the projection always has one), so blank
        // rather than null; the display name matches Identity's tombstone.
        // Assignments stay — see the class docblock.
        StafferProfile::query()->whereKey($subject->userId)->update([
            'listed' => false,
            'username' => null,
            'display_name' => 'Deleted account',
            'email' => '',
        ]);

        StafferMembership::withoutBrandScope()->where('user_id', $subject->userId)->delete();

        // The crew list rows stay, like the assignments: a ULID reference to
        // Identity's tombstone is no personal data, and deleting them would
        // erase who the crew of a past event was. The function a lead typed
        // next to the person is free text about them, so that goes (#661).
        CrewTeamMembership::withoutBrandScope()
            ->whereIn('crew_member_id', CrewMember::withoutBrandScope()->where('user_id', $subject->userId)->select('id'))
            ->update(['function' => null]);

        // After the scrub, so a concurrent page view cannot re-cache the
        // old name between the forget and the update.
        ForgetCrewSectionCache::forgetCrewOf($subject->userId);
    }
}
