<?php

declare(strict_types=1);

namespace Konventix\Gallery\Metrics;

use Konventix\Platform\Observability\MetricDefinition;
use Konventix\Platform\Observability\MetricKind;

/**
 * Gallery's entries in the metric catalogue (ADR-0059):
 * `gallery_images_processed_total{brand,outcome}` — `ready` or `failed`,
 * recorded by `Listeners\Metrics\RecordGalleryMetrics` on this module's own
 * `GalleryImageProcessed`. A failed image shows in the console as failed and
 * nowhere else, so the counter is how anybody sees decoding break.
 */
final class GalleryMetrics
{
    /** @return list<MetricDefinition> */
    public static function definitions(): array
    {
        return [
            new MetricDefinition('gallery_images_processed_total', MetricKind::Counter, 'Gallery uploads processed into variants (D-GAL-05), by outcome: ready, failed.', ['brand', 'outcome']),
        ];
    }
}
