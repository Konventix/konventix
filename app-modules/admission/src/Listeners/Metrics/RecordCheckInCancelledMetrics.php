<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners\Metrics;

use Konventix\Admission\Events\AdmissionCheckInCancelled;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

/**
 * `admission_check_ins_cancelled_total` (#328, ADR-0059): one increment per
 * check-in the door undid. Refusals raise no event and are not counted. The
 * label set is the brand slug only (`.ai/rules/observability.md`).
 */
final class RecordCheckInCancelledMetrics
{
    public function handle(AdmissionCheckInCancelled $event): void
    {
        app(Metrics::class)->increment('admission_check_ins_cancelled_total', [
            'brand' => BrandSlugs::of($event->brandId),
        ]);
    }
}
