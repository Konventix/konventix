<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Staffing\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Events\ShiftPublished;
use Konventix\Staffing\Models\Shift;
use RuntimeException;

/**
 * Makes a draft shift visible for sign-up. Idempotent: publishing a published
 * shift returns it unchanged and emits nothing. A cancelled shift stays
 * cancelled. `ShiftPublished` and the `staffing.shift-published` audit entry
 * follow the commit.
 */
final class PublishShift
{
    use AnnouncesAfterCommit;

    public function handle(Shift $shift, ?string $actorUserId = null): Shift
    {
        return DB::transaction(function () use ($shift, $actorUserId): Shift {
            $locked = Shift::withoutBrandScope()->whereKey($shift->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                throw new RuntimeException(sprintf('Shift [%s] is cancelled and cannot be published.', $locked->id));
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
