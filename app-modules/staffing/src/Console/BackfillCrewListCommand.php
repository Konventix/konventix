<?php

declare(strict_types=1);

namespace Konventix\Staffing\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Console\NormalizeCrewTicketsCommand;
use Konventix\Staffing\Crew\CrewMembership;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;
use Konventix\Staffing\Models\EventSummary;

/**
 * The Staffing half of the data migration behind the crew list (#661,
 * D-CRW-02): every person with an active assignment (accepted or completed) on
 * a shift of an event becomes a `crew_members` row of it, with a cell for the
 * team of each of their shifts. Released and declined assignments make nobody
 * crew. The matrix is then complete without a union of two sources.
 *
 * For events that are still ahead or running it also says `CrewMemberAdded`
 * again for every such person, existing rows included, so a run that was
 * interrupted reaches Admission for the rest; Admission's answer to a person who
 * has their ticket is to do nothing. For events that are over, concluded,
 * archived or cancelled, it writes the rows and announces nothing, so no
 * ticket is issued for them. An event Staffing has no summary of counts as over.
 *
 * Why a command and not a migration: see {@see NormalizeCrewTicketsCommand},
 * the other half, which the two commands share. They are independent and can
 * run in either order. This one revokes nothing and deletes nothing.
 *
 * Safe at any size: assignments are walked in `chunkById` pages, one
 * transaction per person and event. Idempotent: `CrewMembership::reconcile()`
 * is. Sends nothing to anybody: no mail, no notice; the one event is
 * `CrewMemberAdded`, which Admission and the public crew cache listen to.
 * `--dry-run` does the work inside transactions it rolls back and reports the
 * real numbers.
 */
final class BackfillCrewListCommand extends Command
{
    protected $signature = 'staffing:backfill-crew-list
        {--dry-run : Do the work, report it, and roll every change back}
        {--brand= : Only this brand id}
        {--event= : Only this event id}
        {--chunk=500 : Assignments per page}';

    protected $description = 'Turn active shift assignments into crew list rows and cells, and announce them for ticketing (#661)';

    private const array OVER = ['concluded', 'archived', 'cancelled'];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $chunk = max(1, (int) $this->option('chunk'));
        $crew = new CrewMembership;
        $seen = [];
        $totals = ['people' => 0, 'rows_created' => 0, 'cells_created' => 0, 'announced' => 0, 'quiet' => 0];

        Assignment::withoutBrandScope()
            ->join('shifts', 'shifts.id', '=', 'assignments.shift_id')
            ->whereIn('assignments.state', array_map(static fn (AssignmentState $state): string => $state->value, CrewMembership::ACTIVE))
            ->when($this->option('brand'), fn ($query, $brand) => $query->where('assignments.brand_id', $brand))
            ->when($this->option('event'), fn ($query, $event) => $query->where('shifts.event_id', $event))
            ->select('assignments.id', 'assignments.brand_id', 'assignments.user_id', 'shifts.event_id')
            ->chunkById($chunk, function ($assignments) use ($crew, $dry, &$seen, &$totals): void {
                foreach ($assignments as $assignment) {
                    $key = $assignment->brand_id.'|'.$assignment->getAttribute('event_id').'|'.$assignment->user_id;

                    if (isset($seen[$key])) {
                        continue;
                    }

                    $seen[$key] = true;
                    $this->one($crew, $dry, (string) $assignment->brand_id, (string) $assignment->getAttribute('event_id'), (string) $assignment->user_id, $totals);
                }

                // Pages are in assignment order, not person order: the memo is
                // only to skip repeats inside one page and its neighbours.
                if (count($seen) > 50_000) {
                    $seen = [];
                }
            }, 'assignments.id', 'id');

        $verb = $dry ? 'Would handle' : 'Handled';
        $this->components->info("{$verb} {$totals['people']} person-event pair(s): {$totals['rows_created']} crew list row(s) and {$totals['cells_created']} team cell(s) created; announced {$totals['announced']} for ticketing, {$totals['quiet']} for events that are over.");

        if ($dry) {
            $this->components->info('Dry run: nothing was changed.');
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $totals
     */
    private function one(CrewMembership $crew, bool $dry, string $brandId, string $eventId, string $userId, array &$totals): void
    {
        $live = $this->isLive($brandId, $eventId);

        DB::beginTransaction();

        try {
            $existed = $crew->find($brandId, $eventId, $userId) !== null;
            $cellsBefore = $existed ? CrewTeamMembership::withoutBrandScope()->whereIn('crew_member_id', CrewMember::withoutBrandScope()->where('brand_id', $brandId)->where('event_id', $eventId)->where('user_id', $userId)->select('id'))->count() : 0;

            $crew->reconcile($brandId, $eventId, $userId, announce: false);

            $member = $crew->find($brandId, $eventId, $userId);

            if ($member !== null) {
                $totals['rows_created'] += $existed ? 0 : 1;
                $totals['cells_created'] += CrewTeamMembership::withoutBrandScope()->where('crew_member_id', $member->id)->count() - $cellsBefore;

                if ($live) {
                    $crew->announceAdded($member);
                    $totals['announced']++;
                } else {
                    $totals['quiet']++;
                }
            }

            $totals['people']++;
            $dry ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }
    }

    private function isLive(string $brandId, string $eventId): bool
    {
        $state = EventSummary::withoutBrandScope()->where('brand_id', $brandId)->where('event_id', $eventId)->first();

        return $state !== null && ! in_array($state->state, self::OVER, true);
    }
}
