<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Staffing\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Staffing\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Events\ShiftCancelled;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\Shift;

/**
 * Cancels a shift: every live assignment (offered or accepted) is released
 * with reason `shift_cancelled` — each emitting its own `AssignmentReleased`
 * so Admission and notifications react per person — then the shift is marked
 * cancelled and `ShiftCancelled` follows the commit, with the
 * `staffing.shift-cancelled` audit entry for the lead who did it.
 *
 * The shift row and its live assignments are locked, so placements and
 * confirmations (which lock the shift first) serialise with the cancel.
 *
 * Idempotent: cancelling a cancelled shift returns it and emits nothing.
 */
final class CancelShift implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;

    public const string REASON = 'shift_cancelled';

    public static function capability(): BackedEnum
    {
        return Permission::ManageShifts;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function __construct(private readonly ReleaseAssignment $release) {}

    /**
     * @param  string|null  $actorUserId  the lead who cancelled; null for the system
     */
    public function handle(Shift $shift, ?string $actorUserId): Shift
    {
        return DB::transaction(function () use ($shift, $actorUserId): Shift {
            $locked = Shift::withoutBrandScope()->whereKey($shift->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                return $locked;
            }

            $live = Assignment::withoutBrandScope()
                ->where('brand_id', $locked->brand_id)
                ->where('shift_id', $locked->id)
                ->whereIn('state', [AssignmentState::Offered->value, AssignmentState::Accepted->value])
                ->lockForUpdate()
                ->get();

            foreach ($live as $assignment) {
                $this->release->handle($assignment, self::REASON, $actorUserId);
            }

            $cancelledAt = now();
            $locked->forceFill(['cancelled_at' => $cancelledAt, 'version' => $locked->version + 1])->save();

            $this->announce(new ShiftCancelled(
                shiftId: $locked->id,
                teamId: $locked->team_id,
                eventId: $locked->event_id,
                brandId: $locked->brand_id,
                cancelledAt: $cancelledAt->toIso8601String(),
            ));

            $this->announce(new RosterActionRecorded(
                action: 'staffing.shift-cancelled',
                subjectId: $locked->id,
                brandId: $locked->brand_id,
                actorUserId: $actorUserId,
                context: ['team_id' => $locked->team_id, 'event_id' => $locked->event_id, 'released' => $live->count()],
            ));

            return $locked;
        });
    }
}
