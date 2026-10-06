<?php

declare(strict_types=1);

namespace Konventix\Staffing\Listeners;

use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\StafferMembership;

/**
 * #285 (spec B8): crew memberships and shift assignments follow an
 * account merge, inside the merge transaction, ungated. Who assigned a
 * shift (`assigned_by_user_id`) stays — that is the lead's act.
 *
 * Crew membership per brand (`unique(brand_id, user_id)`): the survivor's
 * row stays. A live assignment in a shift role the survivor also holds
 * live (`assignments_one_live_per_person` over offered / accepted /
 * completed) cannot move as it is: the closed account's is set to
 * `released` and then moves with the rest, so the roster history keeps
 * it. This is a direct state write, not `ReleaseAssignment` — no
 * `AssignmentReleased` may leave the merge transaction (a preview would
 * leak it), and the person still fills the slot through the survivor's
 * assignment, so nothing is understaffed. The crew section cache is
 * forgotten for both accounts (the closed account's name leaves the
 * public list), never in a preview.
 */
final class MoveStaffingDataOnAccountsMerged
{
    private const string MODULE = 'staffing';

    private const array LIVE = [
        AssignmentState::Offered->value,
        AssignmentState::Accepted->value,
        AssignmentState::Completed->value,
    ];

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);
        $from = $event->mergedUserId;
        $to = $event->survivingUserId;

        if (! $report->isDryRun()) {
            // Before the rows move: the closed account's accepted shifts are
            // what the cache still lists it on.
            ForgetCrewSectionCache::forgetCrewOf($from);
        }

        $sharedBrands = StafferMembership::withoutBrandScope()->where('user_id', $to)->pluck('brand_id')->all();
        $dropped = StafferMembership::withoutBrandScope()->where('user_id', $from)->whereIn('brand_id', $sharedBrands)->delete();

        for ($i = 0; $i < $dropped; $i++) {
            $report->conflict(self::MODULE, 'Crew membership on the same brand', "Kept the surviving account's entry; the closed account's duplicate was removed.");
        }

        $report->record(self::MODULE, 'Crew memberships', StafferMembership::withoutBrandScope()->where('user_id', $from)->update(['user_id' => $to]));

        $survivorRoles = Assignment::withoutBrandScope()->where('user_id', $to)->whereIn('state', self::LIVE)->pluck('shift_role_id')->all();

        $released = Assignment::withoutBrandScope()
            ->where('user_id', $from)
            ->whereIn('state', self::LIVE)
            ->whereIn('shift_role_id', $survivorRoles)
            ->update(['state' => AssignmentState::Released->value, 'responded_at' => now()]);

        for ($i = 0; $i < $released; $i++) {
            $report->conflict(self::MODULE, 'Shift role both accounts were assigned to', "The surviving account keeps its assignment; the closed account's was released.");
        }

        $report->record(self::MODULE, 'Shift assignments', Assignment::withoutBrandScope()->where('user_id', $from)->update(['user_id' => $to]));

        if (! $report->isDryRun()) {
            ForgetCrewSectionCache::forgetCrewOf($to);
        }
    }
}
