<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Events\ShiftCancelled;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\Shift;

/**
 * Cancels a shift: every live assignment (offered or accepted) is released
 * with reason `shift_cancelled` — each emitting its own `AssignmentReleased`
 * so Admission and notifications react per person — then the shift is marked
 * cancelled and `ShiftCancelled` follows the commit.
 *
 * Idempotent: cancelling a cancelled shift returns it and emits nothing.
 */
final class CancelShift
{
    public const string REASON = 'shift_cancelled';

    public function __construct(private readonly ReleaseAssignment $release) {}

    /**
     * @param  string|null  $actorUserId  the lead who cancelled; consumed by the audit trail (#130 Task 3)
     */
    public function handle(Shift $shift, ?string $actorUserId): Shift
    {
        return DB::transaction(function () use ($shift): Shift {
            $locked = Shift::withoutBrandScope()->whereKey($shift->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                return $locked;
            }

            $live = Assignment::withoutBrandScope()
                ->where('brand_id', $locked->brand_id)
                ->where('shift_id', $locked->id)
                ->whereIn('state', [AssignmentState::Offered->value, AssignmentState::Accepted->value])
                ->get();

            foreach ($live as $assignment) {
                $this->release->handle($assignment, self::REASON);
            }

            $cancelledAt = now();
            $locked->forceFill(['cancelled_at' => $cancelledAt, 'version' => $locked->version + 1])->save();

            $event = new ShiftCancelled(
                shiftId: $locked->id,
                teamId: $locked->team_id,
                eventId: $locked->event_id,
                brandId: $locked->brand_id,
                cancelledAt: $cancelledAt->toIso8601String(),
            );

            DB::afterCommit(static function () use ($event): void {
                event($event);
            });

            return $locked;
        });
    }
}
