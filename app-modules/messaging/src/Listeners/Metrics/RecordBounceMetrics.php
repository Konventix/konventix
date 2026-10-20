<?php

declare(strict_types=1);

namespace Konventix\Messaging\Listeners\Metrics;

use Konventix\Messaging\Events\MessageBounced;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

/** #562 D19: `mail_bounces_total{brand, kind}` from the module's own event. */
final class RecordBounceMetrics
{
    public function handle(MessageBounced $event): void
    {
        app(Metrics::class)->increment('mail_bounces_total', [
            'brand' => BrandSlugs::of($event->brandId),
            'kind' => $event->bounceType,
        ]);
    }
}
