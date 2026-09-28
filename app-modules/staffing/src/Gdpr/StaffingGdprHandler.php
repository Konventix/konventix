<?php

declare(strict_types=1);

namespace Konventix\Staffing\Gdpr;

use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\StafferProfile;

/**
 * Staffing's contribution to GDPR export and deletion.
 *
 * Export is the substantive half: someone asking what an operator knows about
 * them is entitled to see the shifts they worked, the assignments they handed
 * out to others as a lead, and the profile Staffing projected of them (design
 * §6). Deletion blanks the profile's `email` — the one field Staffing keeps
 * only for the assign search — and leaves the assignments alone: an
 * assignment holds a `user_id` and a state, and that ULID is a reference to
 * Identity's tombstone rather than personal data of its own (Round 6
 * D-BATCH). Deleting the rows would erase the crew roster of an event that
 * already happened. The profile's name and handle are overwritten by the
 * profile event Identity replays for the tombstone.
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
        // rather than null. Assignments stay — see the class docblock.
        StafferProfile::query()->whereKey($subject->userId)->update(['email' => '']);
    }
}
