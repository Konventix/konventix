<?php

declare(strict_types=1);

namespace Konventix\Staffing\Listeners;

use Illuminate\Support\Facades\Cache;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Accounts\AfterMergeCommit;
use Konventix\Staffing\Crew\CrewMembership;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;
use Konventix\Staffing\Models\StafferMembership;

/**
 * #285 (spec B8): crew memberships, the crew list and shift assignments follow
 * an account merge, inside the merge transaction, ungated. Who assigned a
 * shift or added a crew member (`assigned_by_user_id`, `added_by_user_id`)
 * stays — that is the lead's act.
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
 *   keeps it.
 * - offered: `declined`, moves.
 * - completed: untouched and not moved — it stays on the closed account
 *   (history is not rewritten) and is reported.
 *
 * The person still fills the slot through the survivor's assignment, but a
 * role needing two or more people is now one short: the shift may be under
 * headcount, and no `ShiftUnderstaffed` is raised. The crew section cache is
 * forgotten for both accounts after the commit, never in a preview.
 *
 * **The crew list (#661):** a closed account's row per event moves to the
 * survivor. Where the survivor has a row of that event already, the survivor's
 * stays; the cells the closed one had move over (the survivor's function wins
 * where both have a cell of a team) and the survivor counts as added by hand
 * if either was. Admission moves the crew ticket by the same rule and collapses
 * two tickets of one event into one. A person whose only active assignment was
 * released by the collision is looked at again (`CrewMembership::reconcile()`),
 * so they stop being crew if nothing else holds them.
 */
final class MoveStaffingDataOnAccountsMerged
{
    private const string MODULE = 'staffing';

    public const string REASON = 'account_merged';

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

        $this->mergeCrewList($from, $to, $report);

        $affected = [];
        $stays = $this->resolveSharedRoles($from, $to, $report, $affected);

        $report->record(self::MODULE, 'Shift assignments', Assignment::withoutBrandScope()
            ->where('user_id', $from)
            ->when($stays !== [], fn ($query) => $query->whereNotIn('id', $stays))
            ->update(['user_id' => $to]));

        // A collision may have taken the survivor's last accepted assignment of
        // an event away from the closed account's crew row that just moved.
        foreach ($affected as [$brandId, $eventId]) {
            (new CrewMembership)->reconcile($brandId, $eventId, $to);
        }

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
     * @param  list<array{0: string, 1: string}>  $affected  brand and event of every collision that ended a row, filled here
     * @return list<string> ids that must stay on the closed account
     */
    private function resolveSharedRoles(string $from, string $to, AccountMergeReport $report, array &$affected): array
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
                $report->conflict(self::MODULE, 'Shift role both accounts were assigned to', "The surviving account keeps its assignment; the closed account's completed shift stays on the closed account.");

                continue;
            }

            $released = $assignment->state === AssignmentState::Accepted;

            $assignment->forceFill([
                'state' => $released ? AssignmentState::Released : AssignmentState::Declined,
                'responded_at' => now(),
            ])->save();

            $report->conflict(self::MODULE, 'Shift role both accounts were assigned to', "The surviving account keeps its assignment; the closed account's was released.");

            $shift = $assignment->shift()->withoutGlobalScopes()->firstOrFail();
            $affected[] = [(string) $assignment->brand_id, (string) $shift->event_id];
        }

        return $stays;
    }

    /**
     * Moves the closed account's crew list rows (#661) to the survivor, one per
     * event, merging into the survivor's row where there is one.
     */
    private function mergeCrewList(string $from, string $to, AccountMergeReport $report): void
    {
        $moved = 0;

        foreach (CrewMember::withoutBrandScope()->where('user_id', $from)->get() as $row) {
            $survivor = CrewMember::withoutBrandScope()
                ->where('brand_id', $row->brand_id)
                ->where('event_id', $row->event_id)
                ->where('user_id', $to)
                ->first();

            if ($survivor === null) {
                $row->forceFill(['user_id' => $to])->save();
                $moved++;

                continue;
            }

            foreach (CrewTeamMembership::withoutBrandScope()->where('crew_member_id', $row->id)->get() as $cell) {
                $own = CrewTeamMembership::withoutBrandScope()
                    ->where('crew_member_id', $survivor->id)
                    ->where('team_id', $cell->team_id)
                    ->first();

                if ($own === null) {
                    $cell->forceFill(['crew_member_id' => $survivor->id])->save();

                    continue;
                }

                $own->forceFill([
                    'function' => $own->function ?? $cell->function,
                    'from_shift' => $own->from_shift && $cell->from_shift,
                ])->save();
                $cell->delete();
            }

            if ($row->added_manually && ! $survivor->added_manually) {
                $survivor->forceFill(['added_manually' => true])->save();
            }

            $row->delete();
            $report->conflict(self::MODULE, 'Crew list entry of the same event', "Kept the surviving account's entry and merged the closed account's teams into it.");
        }

        $report->record(self::MODULE, 'Crew list entries', $moved);
    }
}
