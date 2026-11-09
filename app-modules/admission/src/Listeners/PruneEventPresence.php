<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Models\EventPresence;
use Konventix\Compliance\Events\RetentionPeriodElapsed;
use Konventix\Compliance\Retention\CountsRetention;

/**
 * Admission discharging Compliance's retention rule for presence rows
 * (#699, D-CPL-01): one row per person and event with where they last
 * scanned and until when the live hub stays open to them (D-HUB-01).
 *
 * The row is live state. Once the event is over the hub window is closed and
 * nothing reads the row any more except `ProjectEventPresence`'s own
 * bookkeeping, so it can go earlier than the check-ins it was derived from.
 * Nothing outside Admission reads this table, and "was there" does not come
 * from here (`AdmissionEventAttendance` reads check-ins), so deleting it
 * changes no answer.
 *
 * Event-scoped; a signal without an event id is ignored. Idempotent for the
 * daily re-emission.
 *
 * Registered explicitly in `AdmissionServiceProvider` — modular event
 * discovery is off and must stay off (.ai/rules/listeners.md).
 */
final class PruneEventPresence implements CountsRetention
{
    public const string CATEGORY = 'admission.presence';

    public function handle(RetentionPeriodElapsed $event): void
    {
        if ($event->dataCategory !== self::CATEGORY || $event->eventId === null) {
            return;
        }

        $this->rows($event)->delete();
    }

    /**
     * @return array<string, int>
     */
    public function countFor(RetentionPeriodElapsed $event): array
    {
        if ($event->dataCategory !== self::CATEGORY || $event->eventId === null) {
            return [];
        }

        return $this->rows($event)
            ->toBase()
            ->selectRaw('brand_id, count(*) as n')
            ->groupBy('brand_id')
            ->pluck('n', 'brand_id')
            ->map(fn (mixed $n): int => (int) $n)
            ->all();
    }

    /**
     * @return Builder<EventPresence>
     */
    private function rows(RetentionPeriodElapsed $event): Builder
    {
        return EventPresence::withoutBrandScope()
            ->where('event_id', $event->eventId)
            ->when($event->brandId !== null, fn ($query) => $query->where('brand_id', $event->brandId));
    }
}
