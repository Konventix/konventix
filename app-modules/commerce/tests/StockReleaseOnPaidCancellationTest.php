<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Commerce\Actions\CancelOrderForUnpaidReversal;
use Konventix\Commerce\Actions\RefundOrder;
use Konventix\Commerce\Data\StockReleaseSelectionData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Compliance\Models\AuditLogEntry;

/**
 * #190: cancelling a PAID order never gives product stock back by itself.
 * The refund names the lines "not handed out yet"; the unpaid-reversal sweep
 * releases nothing and leaves a note.
 *
 * @return array{0: Order, 1: list<OrderLine>, 2: list<ProductVariant>}
 */
function stockReleaseTestPaidOrder(): array
{
    test()->withBrand();

    $order = Order::factory()->paid()->create(['settles_type' => 'cart', 'settles_id' => (string) Str::ulid()]);
    $lines = [];
    $variants = [];

    foreach ([1, 2] as $position) {
        $variant = ProductVariant::factory()->for(Product::factory()->create(), 'product')->withCapacity(10)->create();
        $variant->forceFill(['stock_consumed' => 3])->save();
        $variants[] = $variant;
        $lines[] = OrderLine::factory()->forOrder($order)->create([
            'position' => $position,
            'settles_kind' => 'product',
            'settles_ref' => $variant->getKey(),
            'quantity' => 2,
        ]);
    }

    return [$order, $lines, $variants];
}

it('puts back exactly the ticked line when a paid order is refunded', function (): void {
    [$order, $lines, $variants] = stockReleaseTestPaidOrder();

    $refunded = app(RefundOrder::class)->handle(
        $order,
        reasonCode: 'customer-request',
        stockReleases: [new StockReleaseSelectionData((string) $lines[0]->getKey(), 2)],
    );

    expect($refunded->status)->toBe(OrderStatus::Refunded)
        ->and($variants[0]->refresh()->stock_consumed)->toBe(1)
        ->and($variants[1]->refresh()->stock_consumed)->toBe(3)
        ->and($lines[0]->refresh()->stock_released)->toBe(2)
        ->and($lines[1]->refresh()->stock_released)->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'commerce.order.stock-released')->where('subject_id', $order->id)->count())->toBe(1);
});

it('releases no stock when the refund names no line', function (): void {
    [$order, , $variants] = stockReleaseTestPaidOrder();

    app(RefundOrder::class)->handle($order, reasonCode: 'customer-request');

    expect($variants[0]->refresh()->stock_consumed)->toBe(3)
        ->and($variants[1]->refresh()->stock_consumed)->toBe(3);
});

it('refuses a line of another order and refunds nothing', function (): void {
    [$order, , $variants] = stockReleaseTestPaidOrder();
    [, $foreignLines] = stockReleaseTestPaidOrder();

    expect(fn () => app(RefundOrder::class)->handle(
        $order,
        reasonCode: 'customer-request',
        stockReleases: [new StockReleaseSelectionData((string) $foreignLines[0]->getKey(), 1)],
    ))->toThrow(RuntimeException::class);

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($variants[0]->refresh()->stock_consumed)->toBe(3);
});

it('refuses more units than the line has and a second release beyond what is left', function (): void {
    [$order, $lines] = stockReleaseTestPaidOrder();

    expect(fn () => app(RefundOrder::class)->handle(
        $order,
        reasonCode: 'customer-request',
        stockReleases: [new StockReleaseSelectionData((string) $lines[0]->getKey(), 3)],
    ))->toThrow(RuntimeException::class);

    expect($order->fresh()->status)->toBe(OrderStatus::Paid);
});

it('releases nothing in the unpaid-reversal cancellation and leaves a note on the order', function (): void {
    [$order, , $variants] = stockReleaseTestPaidOrder();
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    $cancelled = app(CancelOrderForUnpaidReversal::class)->handle($order);

    expect($cancelled->status)->toBe(OrderStatus::Cancelled)
        ->and($variants[0]->refresh()->stock_consumed)->toBe(3)
        ->and($variants[1]->refresh()->stock_consumed)->toBe(3)
        ->and($order->fresh()->stock_note)->toBe(CancelOrderForUnpaidReversal::STOCK_NOTE);
});

it('leaves no note when the reversed order has no product line', function (): void {
    test()->withBrand();
    $order = Order::factory()->paid()->create();
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    app(CancelOrderForUnpaidReversal::class)->handle($order);

    expect($order->fresh()->stock_note)->toBeNull();
});
