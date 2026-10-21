<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners\Metrics;

use Konventix\Commerce\Events\OrderLineHandedOver;
use Konventix\Commerce\Events\OrderLinePrepared;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

/**
 * `konventix_pickup_lines_total{brand, outcome}` (ADR-0059, ADR-0087): a goods
 * line prepared, handed over in part, or handed over to its last unit — the
 * pickup point's throughput on the sale day.
 */
final class RecordPickupMetrics
{
    public function handle(OrderLinePrepared|OrderLineHandedOver $event): void
    {
        $outcome = match (true) {
            $event instanceof OrderLinePrepared => 'prepared',
            $event->completed => 'handed_over',
            default => 'partial',
        };

        app(Metrics::class)->increment('pickup_lines_total', [
            'brand' => BrandSlugs::of($event->brandId),
            'outcome' => $outcome,
        ]);
    }
}
