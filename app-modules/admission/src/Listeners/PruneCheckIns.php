<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Compliance\Events\RetentionPeriodElapsed;
use Konventix\Compliance\Retention\CountsRetention;

/**
 * Admission discharging Compliance's retention rule for check-ins (#699,
 * D-CPL-01): every scan at a door, accepted or rejected, of an event whose
 * period has run out.
 *
 * A check-in says who walked in and when, which is attendance data. The door
 * needs it during the event, support needs it for a while after, and then it
 * has no purpose. It is not invoice data and does not inherit the invoice's
 * ten-year floor: the refund block of ADR-0037 reads Commerce's own read
 * model, not these rows.
 *
 * **What deleting costs, said plainly:** `AdmissionEventAttendance` ("was at
 * that event", the coupon audience rule `event_attended`) answers from these
 * rows. Once an event's check-ins are deleted, nobody counts as having
 * attended it. That is the operator's call when choosing the period, which is
 * why the category ships without a rule.
 *
 * Event-scoped: a signal without an event id is ignored, and the delete only
 * reaches scans of admissions of that event. A rejected scan of a code that
 * matched no admission has no event and is not covered by this category.
 * Idempotent for the daily re-emission.
 *
 * Registered explicitly in `AdmissionServiceProvider` — modular event
 * discovery is off and must stay off (.ai/rules/listeners.md).
 */
final class PruneCheckIns implements CountsRetention
{
    public const string CATEGORY = 'admission.check-ins';

    public function handle(RetentionPeriodElapsed $event): void
    {
        if ($event->dataCategory !== self::CATEGORY || $event->eventId === null) {
            return;
        }

        $this->scans($event)->delete();
    }

    /**
     * @return array<string, int>
     */
    public function countFor(RetentionPeriodElapsed $event): array
    {
        if ($event->dataCategory !== self::CATEGORY || $event->eventId === null) {
            return [];
        }

        return $this->scans($event)
            ->toBase()
            ->selectRaw('brand_id, count(*) as n')
            ->groupBy('brand_id')
            ->pluck('n', 'brand_id')
            ->map(fn (mixed $n): int => (int) $n)
            ->all();
    }

    /**
     * @return Builder<CheckIn>
     */
    private function scans(RetentionPeriodElapsed $event): Builder
    {
        return CheckIn::withoutBrandScope()
            ->when($event->brandId !== null, fn ($query) => $query->where('brand_id', $event->brandId))
            ->whereIn('admission_id', Admission::withoutBrandScope()
                ->where('event_id', $event->eventId)
                ->select('admissions.id')
                ->toBase());
    }
}
