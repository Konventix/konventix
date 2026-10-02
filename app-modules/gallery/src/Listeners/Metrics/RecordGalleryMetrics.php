<?php

declare(strict_types=1);

namespace Konventix\Gallery\Listeners\Metrics;

use Konventix\Gallery\Events\GalleryImageProcessed;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

/**
 * The recorder behind `gallery_images_processed_total` (ADR-0059). No
 * try/catch: `Metrics` reports a storage failure instead of propagating it.
 * Scoped bindings are resolved inside the handler (`.ai/rules/listeners.md`).
 */
final class RecordGalleryMetrics
{
    public function handle(GalleryImageProcessed $event): void
    {
        app(Metrics::class)->increment('gallery_images_processed_total', [
            'brand' => BrandSlugs::of($event->brandId),
            'outcome' => $event->outcome,
        ]);
    }
}
