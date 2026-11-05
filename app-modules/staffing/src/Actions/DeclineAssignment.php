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
use Konventix\Staffing\Exceptions\StaffingRefused;
use Konventix\Staffing\Models\Assignment;

/**
 * A lead turns down an offered assignment on an approval team (#130).
 *
 * No domain event: nobody was ever rostered, so Admission has no badge to
 * withdraw and the roster had no hole the offer was filling. Only the audit
 * trail records it. Idempotent on an already-declined offer; an accepted
 * assignment is released, not declined.
 */
final class DeclineAssignment implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageAssignments;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Assignment $assignment, ?string $actorUserId = null): Assignment
    {
        return DB::transaction(function () use ($assignment, $actorUserId): Assignment {
            $locked = Assignment::withoutBrandScope()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();

            if ($locked->state === AssignmentState::Declined) {
                return $locked;
            }

            if ($locked->state !== AssignmentState::Offered) {
                throw StaffingRefused::notOpen($locked->id, $locked->state->value, 'declined');
            }

            $locked->forceFill([
                'state' => AssignmentState::Declined,
                'responded_at' => now(),
            ])->save();

            $this->announce(new RosterActionRecorded(
                action: 'staffing.declined',
                subjectId: $locked->id,
                brandId: $locked->brand_id,
                actorUserId: $actorUserId,
                context: ['shift_id' => $locked->shift_id, 'shift_role_id' => $locked->shift_role_id, 'user_id' => $locked->user_id],
            ));

            return $locked;
        });
    }
}
