<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners\Metrics;

use Konventix\Commerce\Events\PickupReminderSent;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

/**
 * `konventix_pickup_reminders_total{brand, outcome}` (ADR-0059, D-COM-32): the
 * day-before pickup reminders by what became of them — sent, refused (no
 * address) or failed (retried on the next tick). A run of `failed` on the
 * morning before an event is a mail pipeline that is down.
 */
final class RecordPickupReminderMetrics
{
    public function handle(PickupReminderSent $event): void
    {
        app(Metrics::class)->increment('pickup_reminders_total', [
            'brand' => BrandSlugs::of($event->brandId),
            'outcome' => $event->outcome,
        ]);
    }
}
