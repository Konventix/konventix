<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners\Metrics;

use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\OrderPlaced;
use Konventix\Commerce\Orders\AbandonedCheckouts;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;
use Konventix\Platform\Observability\RecordsAfterCommit;

/**
 * One listener for the order outcomes (ADR-0059). Money is counted as cents
 * per brand and currency, never per person (#111's boundary).
 *
 * An abandoned checkout (D-CHK-01, D-CHK-05) still arrives as
 * `OrderCancelled` — that is what releases its coupon use, stock and
 * registration line — but is counted as `abandoned`, never as `cancelled`:
 * the cancellation rate is what an operator watches for real trouble, and
 * production's was four abandoned Stripe checkouts out of four.
 *
 * `OrderPaid` is fired inside the payment's transaction: the counter is
 * written after the commit and a failure there is reported, never allowed to
 * roll the payment back (#718, {@see RecordsAfterCommit}).
 */
final class RecordOrderMetrics
{
    use RecordsAfterCommit;

    public function handle(OrderPlaced|OrderPaid|OrderCancelled $event): void
    {
        $this->recordAfterCommit(fn () => $this->record($event));
    }

    private function record(OrderPlaced|OrderPaid|OrderCancelled $event): void
    {
        $metrics = app(Metrics::class);
        $brand = BrandSlugs::of($event->brandId);

        $outcome = match ($event::class) {
            OrderPlaced::class => 'placed',
            OrderPaid::class => 'paid',
            OrderCancelled::class => $event->reasonCode === AbandonedCheckouts::REASON ? 'abandoned' : 'cancelled',
        };

        $metrics->increment('orders_total', ['brand' => $brand, 'outcome' => $outcome]);

        if ($event instanceof OrderPaid) {
            $metrics->increment('order_paid_amount_cents_total', ['brand' => $brand, 'currency' => $event->currency], (float) round(((float) $event->amountPaid) * 100));
        }
    }
}
