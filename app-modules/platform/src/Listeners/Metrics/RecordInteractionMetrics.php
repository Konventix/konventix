<?php

declare(strict_types=1);

namespace Konventix\Platform\Listeners\Metrics;

use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Events\ReportFiled;
use Konventix\Platform\Events\ReportResolved;
use Konventix\Platform\Observability\Metrics;

/**
 * Counts the moderation load (ADR-0059). A report on a comment carries
 * module `platform`: naming the comment's subject module would cost a read
 * per event, and `platform` is a bounded label that says "a comment".
 */
final class RecordInteractionMetrics
{
    public function filed(ReportFiled $event): void
    {
        app(Metrics::class)->increment('platform_interaction_reports_total', [
            'brand' => BrandSlugs::of($event->brandId),
            'module' => $event->module,
        ]);
    }

    public function resolved(ReportResolved $event): void
    {
        app(Metrics::class)->increment('platform_interaction_reports_resolved_total', [
            'brand' => BrandSlugs::of($event->brandId),
            'module' => $event->module,
            'state' => $event->state,
        ], (float) $event->reportCount);
    }
}
