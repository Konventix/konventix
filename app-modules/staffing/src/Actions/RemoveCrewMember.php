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
use Konventix\Staffing\Crew\CrewMembership;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\Shift;

/**
 * A lead takes a person off the crew list (#661, D-CRW-02). Their crew ticket
 * is revoked (`CrewMemberRemoved`), also after a check-in: whoever is not crew
 * keeps no door access.
 *
 * A person who still holds shifts of the event cannot stay on them as crew
 * that does not exist, so those assignments are released first, each with the
 * reason `removed_from_crew` and its own audit entry. That is the one case
 * where this Action changes the roster; the console says so before the lead
 * confirms (the dialog counts the shifts).
 *
 * Idempotent: the row is re-read under a lock, and a second call finds nothing
 * to do.
 */
final class RemoveCrewMember implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;

    public const string REASON = 'removed_from_crew';

    public function __construct(private readonly ReleaseAssignment $release) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageAssignments;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(CrewMember $member, ?string $actorUserId = null): void
    {
        DB::transaction(function () use ($member, $actorUserId): void {
            $locked = CrewMember::withoutBrandScope()->whereKey($member->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $held = Assignment::withoutBrandScope()
                ->where('brand_id', $locked->brand_id)
                ->where('user_id', $locked->user_id)
                ->whereIn('state', [AssignmentState::Offered->value, AssignmentState::Accepted->value])
                ->whereIn('shift_id', Shift::withoutBrandScope()->where('brand_id', $locked->brand_id)->where('event_id', $locked->event_id)->select('id'))
                ->lockForUpdate()
                ->get();

            foreach ($held as $assignment) {
                $this->release->handle($assignment, self::REASON, $actorUserId);
            }

            // Releasing the last shift of a person who was never added by hand
            // already dropped the row and announced it; only a manual member
            // (or one with completed shifts only) is still here.
            $remaining = CrewMember::withoutBrandScope()->whereKey($locked->id)->first();

            if ($remaining !== null) {
                (new CrewMembership)->remove($remaining);
            }

            $this->announce(new RosterActionRecorded(
                action: 'staffing.crew-removed',
                subjectId: $locked->id,
                brandId: $locked->brand_id,
                actorUserId: $actorUserId,
                context: ['event_id' => $locked->event_id, 'user_id' => $locked->user_id, 'released_shifts' => $held->count()],
            ));
        });
    }
}
