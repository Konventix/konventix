<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\Staffing\Actions\Concerns\ResolvesShiftWindow;
use Konventix\Staffing\Data\ShiftInput;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\Team;

/**
 * Creates a draft shift with its roles. Drafts are invisible to volunteers
 * until `PublishShift`; the brand comes from the team (ADR-0010).
 */
final class CreateShift
{
    use ResolvesShiftWindow;

    public function handle(EventSummary $event, Team $team, ShiftInput $input): Shift
    {
        if ($team->event_id !== $event->event_id || $team->brand_id !== $event->brand_id) {
            throw new InvalidArgumentException(sprintf('Team [%s] does not belong to event [%s].', $team->id, $event->event_id));
        }

        [$start, $end] = $this->window($event, $input);

        return DB::transaction(function () use ($event, $team, $input, $start, $end): Shift {
            // Shared lock on the team: `DeleteTeam` takes it exclusively, so a
            // team cannot be deleted under a shift being created on it.
            Team::withoutBrandScope()->where('brand_id', $team->brand_id)->sharedLock()->findOrFail($team->id);

            $shift = new Shift([
                'team_id' => $team->id,
                'event_id' => $event->event_id,
                'title' => $input->title,
                'starts_at' => $start,
                'ends_at' => $end,
            ]);
            $shift->forceFill(['brand_id' => $team->brand_id])->save();

            foreach ($input->roles as $role) {
                $row = new ShiftRole([
                    'shift_id' => $shift->id,
                    'name' => $role->name,
                    'admission_role' => $role->admissionRole,
                    'required_headcount' => $role->requiredHeadcount,
                ]);
                $row->forceFill(['brand_id' => $team->brand_id])->save();
            }

            return $shift->refresh();
        });
    }
}
