<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners\Metrics;

use Konventix\Commerce\Events\CouponRedeemed;
use Konventix\Commerce\Events\CouponRedemptionReleased;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

/**
 * Coupon uses from Commerce's own events (ADR-0059, ruling R5). Amounts as
 * cents per brand and currency, never per person or per code — codes are
 * unbounded and some are personal.
 */
final class RecordCouponMetrics
{
    public function handle(CouponRedeemed|CouponRedemptionReleased $event): void
    {
        $metrics = app(Metrics::class);
        $brand = BrandSlugs::of($event->brandId);

        $metrics->increment('coupon_redemptions_total', [
            'brand' => $brand,
            'state' => $event instanceof CouponRedeemed ? 'spent' : 'released',
        ]);

        if ($event instanceof CouponRedeemed) {
            $metrics->increment(
                'coupon_discount_gross_cents_total',
                ['brand' => $brand, 'currency' => $event->currency],
                (float) round(((float) $event->discountGross) * 100),
            );
        }
    }
}
