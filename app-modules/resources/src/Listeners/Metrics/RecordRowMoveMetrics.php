<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners\Metrics;

use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;
use Konventix\Resources\Events\RowClaimMoved;

/**
 * `resource_row_moves_total` (ADR-0059, row tickets design §7.3 and §12):
 * one count per buyer's switch or organiser's move of a row ticket, by who
 * moved it and what became of it. A refusal arrives once the attempt has
 * rolled back (`AfterSettlement`), so this never queries inside an aborted
 * transaction.
 *
 * Scoped bindings are resolved inside handle() (.ai/rules/listeners.md).
 */
final class RecordRowMoveMetrics
{
    public function handle(RowClaimMoved $event): void
    {
        app(Metrics::class)->increment('resource_row_moves_total', [
            'brand' => BrandSlugs::of($event->brandId),
            'actor' => $event->actorType,
            'outcome' => $event->outcome,
        ]);
    }
}
