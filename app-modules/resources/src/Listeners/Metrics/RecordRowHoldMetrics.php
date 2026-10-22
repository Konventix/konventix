<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners\Metrics;

use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;
use Konventix\Resources\Events\RowHoldRecorded;

/**
 * `resource_row_holds_total` (ADR-0059, row tickets design §12): one count
 * per outcome of a row ticket's row — the outcome is the label, the row and
 * the claim are not (bounded labels, .ai/rules/observability.md).
 *
 * Scoped bindings are resolved inside handle() (.ai/rules/listeners.md).
 */
final class RecordRowHoldMetrics
{
    public function handle(RowHoldRecorded $event): void
    {
        app(Metrics::class)->increment('resource_row_holds_total', [
            'brand' => BrandSlugs::of($event->brandId),
            'outcome' => $event->outcome,
        ]);
    }
}
