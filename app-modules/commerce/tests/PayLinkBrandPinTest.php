<?php

declare(strict_types=1);

use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Settlement\PayLink;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * `PayLink::deadlineReversalFor()` is pinned to the order's own brand
 * (ADR-0010): a mail listener or a sweep runs without brand context, and
 * the ambient scope used to answer null there.
 */
it('finds the deadline reversal without a brand context and never from another brand', function (): void {
    $this->withBrand();

    $order = Order::factory()->create(['status' => OrderStatus::PaymentReversed]);
    $reversal = PaymentReversal::factory()->create(['order_id' => $order->id]);

    app(BrandContext::class)->forget();

    expect(app(PayLink::class)->deadlineReversalFor($order)?->id)->toBe($reversal->id);

    // The same order id under another brand's row is not this order's.
    $reversal->forceFill(['brand_id' => Brand::factory()->create()->id])->saveQuietly();

    expect(app(PayLink::class)->deadlineReversalFor($order))->toBeNull();
});
