<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Staffing\Events\ShiftPublished;
use Konventix\Staffing\Models\Shift;
use RuntimeException;

/**
 * Makes a draft shift visible for sign-up. Idempotent: publishing a published
 * shift returns it unchanged and emits nothing. A cancelled shift stays
 * cancelled.
 */
final class PublishShift
{
    public function handle(Shift $shift): Shift
    {
        return DB::transaction(function () use ($shift): Shift {
            $locked = Shift::withoutBrandScope()->whereKey($shift->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                throw new RuntimeException(sprintf('Shift [%s] is cancelled and cannot be published.', $locked->id));
            }

            if ($locked->isPublished()) {
                return $locked;
            }

            $publishedAt = now();
            $locked->forceFill(['published_at' => $publishedAt])->save();

            $event = new ShiftPublished(
                shiftId: $locked->id,
                teamId: $locked->team_id,
                eventId: $locked->event_id,
                brandId: $locked->brand_id,
                publishedAt: $publishedAt->toIso8601String(),
            );

            DB::afterCommit(static function () use ($event): void {
                event($event);
            });

            return $locked;
        });
    }
}
