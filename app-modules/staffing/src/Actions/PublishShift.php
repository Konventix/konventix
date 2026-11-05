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
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Events\ShiftPublished;
use Konventix\Staffing\Exceptions\StaffingRefused;
use Konventix\Staffing\Models\Shift;

/**
 * Makes a draft shift visible for sign-up. Idempotent: publishing a published
 * shift returns it unchanged and emits nothing. A cancelled shift stays
 * cancelled. `ShiftPublished` and the `staffing.shift-published` audit entry
 * follow the commit.
 */
final class PublishShift implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageShifts;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Shift $shift, ?string $actorUserId = null): Shift
    {
        return DB::transaction(function () use ($shift, $actorUserId): Shift {
            $locked = Shift::withoutBrandScope()->whereKey($shift->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                throw StaffingRefused::cancelled($locked->id, 'published');
            }

            if ($locked->isPublished()) {
                return $locked;
            }

            $publishedAt = now();
            $locked->forceFill(['published_at' => $publishedAt])->save();

            $this->announce(new ShiftPublished(
                shiftId: $locked->id,
                teamId: $locked->team_id,
                eventId: $locked->event_id,
                brandId: $locked->brand_id,
                publishedAt: $publishedAt->toIso8601String(),
            ));

            $this->announce(new RosterActionRecorded(
                action: 'staffing.shift-published',
                subjectId: $locked->id,
                brandId: $locked->brand_id,
                actorUserId: $actorUserId,
                context: ['team_id' => $locked->team_id, 'event_id' => $locked->event_id],
            ));

            return $locked;
        });
    }
}
