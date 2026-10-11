<?php

declare(strict_types=1);

namespace Konventix\Staffing\Listeners;

use Illuminate\Support\Facades\Cache;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Accounts\AfterMergeCommit;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Events\AssignmentReleased;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\StafferMembership;

/**
 * #285 (spec B8): crew memberships and shift assignments follow an
 * account merge, inside the merge transaction, ungated. Who assigned a
 * shift (`assigned_by_user_id`) stays — that is the lead's act.
 *
 * Crew membership per brand (`unique(brand_id, user_id)`): the survivor's
 * row stays. `assignments_one_live_per_person` is unique over offered /
 * accepted / completed per shift role, so a closed-account row in one of
 * those states in a role the survivor also holds live cannot move as it is.
 * It ends as `ReleaseAssignment` / `DeclineAssignment` would end it, written
 * straight to the table (no action: its audit entry and `ShiftUnderstaffed`
 * must not leave a merge transaction):
 *
 * - accepted: `released`, then it moves with the rest so the roster history
 *   keeps it. `AssignmentReleased` is announced after the merge commits (a
 *   rolled-back merge or a preview discards it) — the sanctioned exception to
 *   "listeners dispatch nothing": Admission's listener revokes the crew
 *   badge behind the assignment, which by then belongs to the survivor, so
 *   without it the survivor would hold a live badge for a released slot.
 * - offered: `declined`, moves. No badge exists for an offer.
 * - completed: untouched and not moved — it stays on the closed account
 *   (history is not rewritten) and is reported. Its crew badge stays with it:
 *   the assignment is registered with the report as kept on the closed
 *   account (`KEPT_KIND`) and Admission's listener leaves the badge and its
 *   scans there (#432).
 *
 * The person still fills the slot through the survivor's assignment, but a
 * role needing two or more people is now one short: the shift may be under
 * headcount, and no `ShiftUnderstaffed` is raised. The crew section cache is
 * forgotten for both accounts after the commit, never in a preview.
 */
final class MoveStaffingDataOnAccountsMerged
{
    private const string MODULE = 'staffing';

    public const string REASON = 'account_merged';

    /** The `AccountMergeReport::keepOnClosedAccount()` kind Admission reads to leave the crew badge behind. */
    public const string KEPT_KIND = 'staffing.assignment';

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

        // Read before the rows move: the closed account's accepted shifts are
        // what the cache still lists it on.
        $closedCrewKeys = $report->isDryRun() ? [] : ForgetCrewSectionCache::crewKeysOf($from);

        $sharedBrands = StafferMembership::withoutBrandScope()->where('user_id', $to)->pluck('brand_id')->all();
        $dropped = StafferMembership::withoutBrandScope()->where('user_id', $from)->whereIn('brand_id', $sharedBrands)->delete();

        for ($i = 0; $i < $dropped; $i++) {
            $report->conflict(self::MODULE, 'Crew membership on the same brand', "Kept the surviving account's entry; the closed account's duplicate was removed.");
        }

        $report->record(self::MODULE, 'Crew memberships', StafferMembership::withoutBrandScope()->where('user_id', $from)->update(['user_id' => $to]));

        $stays = $this->resolveSharedRoles($from, $to, $report);

        $report->record(self::MODULE, 'Shift assignments', Assignment::withoutBrandScope()
            ->where('user_id', $from)
            ->when($stays !== [], fn ($query) => $query->whereNotIn('id', $stays))
            ->update(['user_id' => $to]));

        if (! $report->isDryRun()) {
            AfterMergeCommit::run(static function () use ($closedCrewKeys, $to): void {
                foreach ([...$closedCrewKeys, ...ForgetCrewSectionCache::crewKeysOf($to)] as $key) {
                    Cache::forget($key);
                }
            });
        }
    }

    /**
     * Ends the closed account's live rows in roles the survivor holds live.
     *
     * @return list<string> ids that must stay on the closed account
     */
    private function resolveSharedRoles(string $from, string $to, AccountMergeReport $report): array
    {
        $survivorRoles = Assignment::withoutBrandScope()->where('user_id', $to)->whereIn('state', self::LIVE)->pluck('shift_role_id')->all();

        $colliding = Assignment::withoutBrandScope()
            ->where('user_id', $from)
            ->whereIn('state', self::LIVE)
            ->whereIn('shift_role_id', $survivorRoles)
            ->get();

        $stays = [];

        foreach ($colliding as $assignment) {
            if ($assignment->state === AssignmentState::Completed) {
                $stays[] = $assignment->getKey();
                $report->keepOnClosedAccount(self::KEPT_KIND, (string) $assignment->getKey());
                $report->conflict(self::MODULE, 'Shift role both accounts were assigned to', "The surviving account keeps its assignment; the closed account's completed shift stays on the closed account.");

                continue;
            }

            $released = $assignment->state === AssignmentState::Accepted;

            $assignment->forceFill([
                'state' => $released ? AssignmentState::Released : AssignmentState::Declined,
                'responded_at' => now(),
            ])->save();

            $report->conflict(self::MODULE, 'Shift role both accounts were assigned to', "The surviving account keeps its assignment; the closed account's was released.");

            if ($released && ! $report->isDryRun()) {
                $this->announceRelease($assignment, $to);
            }
        }

        return $stays;
    }

    /**
     * `AssignmentReleased` after the merge commits, in the assignment's own
     * brand (the merge runs on the operator host, with none): Admission
     * revokes the crew badge behind it. Never `ShiftUnderstaffed`, never the
     * roster audit entry — the merge's own audit entry covers the change.
     */
    private function announceRelease(Assignment $assignment, string $survivorId): void
    {
        $shift = $assignment->shift()->withoutGlobalScopes()->firstOrFail();
        $brand = Brand::query()->find($assignment->brand_id);

        $released = new AssignmentReleased(
            assignmentId: (string) $assignment->getKey(),
            shiftId: (string) $shift->getKey(),
            eventId: (string) $shift->event_id,
            brandId: (string) $assignment->brand_id,
            userId: $survivorId,
            reason: self::REASON,
            releasedAt: now()->toIso8601String(),
        );

        AfterMergeCommit::run(static function () use ($released, $brand): void {
            if ($brand === null) {
                event($released);

                return;
            }

            app(BrandContext::class)->withBrand($brand, static function () use ($released): void {
                event($released);
            });
        });
    }
}
