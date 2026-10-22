<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners\Metrics;

use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;
use Konventix\Resources\Events\RowSeatReminderSent;

/**
 * `konventix_resource_row_reminders_total{brand, stage, outcome}` (ADR-0059,
 * D-RES-13): the row-seat reminders by stage (`7d`, `1d`) and what became of
 * them — sent, refused (no address) or failed (retried on the next tick). A
 * run of `failed` on the morning before an event is a mail pipeline that is
 * down.
 *
 * Scoped bindings are resolved inside handle() (.ai/rules/listeners.md).
 */
final class RecordRowReminderMetrics
{
    public function handle(RowSeatReminderSent $event): void
    {
        app(Metrics::class)->increment('resource_row_reminders_total', [
            'brand' => BrandSlugs::of($event->brandId),
            'stage' => $event->stage,
            'outcome' => $event->outcome,
        ]);
    }
}
