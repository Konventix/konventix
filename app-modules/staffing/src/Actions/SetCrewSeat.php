<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Seating\SeatCategories;
use Konventix\Staffing\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Staffing\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\CrewSeatGranted;
use Konventix\Staffing\Events\CrewSeatRevoked;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Exceptions\SeatCategoryGone;
use Konventix\Staffing\Models\CrewMember;

/**
 * Gives a crew member a seat in a seating category of the event, changes the
 * category, or takes the seat back with null (#803). The crew ticket is an
 * admission and carries no seat (ADR-0005); Registration turns the grant into
 * a free registration with a seating grant after the commit
 * (`CrewSeatGranted`, `CrewSeatRevoked`), and the person picks the place in
 * the ordinary picker.
 *
 * The category must be one the event offers for picking, asked through
 * Platform's `SeatCategories` (never Resources' tables, ADR-0004); otherwise
 * `SeatCategoryGone`. Idempotent: the same category again changes nothing and
 * announces nothing; a lead taking back a seat nobody had does nothing.
 *
 * `$actorUserId` is the lead, null for an API token (the audit entry then
 * names the ambient actor). Rights: `manage-assignments`, as for the rest of
 * the crew list (D-CRW-08, no new capability).
 *
 * @throws SeatCategoryGone
 */
final class SetCrewSeat implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(CrewMember $member, ?string $resourceTypeId, ?string $actorUserId = null): CrewMember
    {
        $resourceTypeId = $resourceTypeId === '' ? null : $resourceTypeId;

        $name = null;

        if ($resourceTypeId !== null) {
            $categories = app(SeatCategories::class)->forEvent($member->brand_id, $member->event_id);
            $name = $categories[$resourceTypeId] ?? throw SeatCategoryGone::for($resourceTypeId);
        }

        return DB::transaction(function () use ($member, $resourceTypeId, $name, $actorUserId): CrewMember {
            $locked = CrewMember::withoutBrandScope()->whereKey($member->id)->lockForUpdate()->first();

            // Removed meanwhile: nobody to seat, nothing to take back.
            if ($locked === null || $locked->seat_resource_type_id === $resourceTypeId) {
                return $locked ?? $member;
            }

            $locked->forceFill(['seat_resource_type_id' => $resourceTypeId])->save();

            if ($resourceTypeId === null) {
                $this->announce(new CrewSeatRevoked(brandId: $locked->brand_id, eventId: $locked->event_id, userId: $locked->user_id));
            } else {
                $this->announce(new CrewSeatGranted(
                    brandId: $locked->brand_id,
                    eventId: $locked->event_id,
                    userId: $locked->user_id,
                    resourceTypeId: $resourceTypeId,
                    resourceTypeName: (string) $name,
                ));
            }

            $this->announce(new RosterActionRecorded(
                action: $resourceTypeId === null ? 'staffing.crew-seat-revoked' : 'staffing.crew-seat-granted',
                subjectId: $locked->id,
                brandId: $locked->brand_id,
                actorUserId: $actorUserId,
                context: ['event_id' => $locked->event_id, 'user_id' => $locked->user_id, 'resource_type_id' => $resourceTypeId],
            ));

            return $locked;
        });
    }
}
