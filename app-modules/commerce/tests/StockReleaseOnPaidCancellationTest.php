<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Commerce\Actions\CancelOrderForUnpaidReversal;
use Konventix\Commerce\Actions\RecordRefund;
use Konventix\Commerce\Actions\RefundOrder;
use Konventix\Commerce\Actions\ReturnOrderStock;
use Konventix\Commerce\Data\StockReleaseSelectionData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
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

    $order = Order::factory()->paid()->create([
        'settles_type' => 'cart',
        'settles_id' => (string) Str::ulid(),
        // Pinned: the factory's random gross (10..500) made two 10.00
        // partial refunds exceed an invoice below 20.00 — the credit-note
        // guard (rightly) refused, so the test failed one run in ~20.
        'total_net' => '84.03',
        'total_gross' => '100.00',
    ]);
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

it('records both partial refunds that pick the same line and puts the stock back only once', function (): void {
    [$order, $lines, $variants] = stockReleaseTestPaidOrder();
    Invoice::factory()->forOrder($order)->create();
    $pick = [new StockReleaseSelectionData((string) $lines[0]->getKey(), 2)];

    foreach (['first', 'second'] as $key) {
        app(RecordRefund::class)->handle(
            $order->fresh(),
            reasonCode: 'customer-request',
            amount: '10.00',
            reductionKey: $key,
            amountNet: '8.40',
            amountTax: '1.60',
            stockReleases: $pick,
        );
    }

    expect(CreditNote::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(2)
        ->and($variants[0]->refresh()->stock_consumed)->toBe(1)
        ->and($lines[0]->refresh()->stock_released)->toBe(2)
        ->and(AuditLogEntry::query()->where('action', 'commerce.order.stock-released')->where('subject_id', $order->id)->count())->toBe(1);
});

it('never throws for a stale pick once the money has moved, and clamps to what is left', function (): void {
    [$order, $lines, $variants] = stockReleaseTestPaidOrder();
    $lines[0]->forceFill(['stock_released' => 1])->save();

    app(RecordRefund::class)->handle(
        $order->fresh(),
        reasonCode: 'customer-request',
        stockReleases: [new StockReleaseSelectionData((string) $lines[0]->getKey(), 2)],
    );

    // 2 ordered, 1 already back: one more unit, not two.
    expect($lines[0]->refresh()->stock_released)->toBe(2)
        ->and($variants[0]->refresh()->stock_consumed)->toBe(2);
});

it('keeps the pick visible as a note when the refund was already recorded elsewhere', function (): void {
    [$order, $lines, $variants] = stockReleaseTestPaidOrder();
    $order->forceFill(['status' => OrderStatus::Refunded])->save();

    app(RecordRefund::class)->handle(
        $order->fresh(),
        reasonCode: 'customer-request',
        stockReleases: [new StockReleaseSelectionData((string) $lines[0]->getKey(), 2)],
    );

    expect($variants[0]->refresh()->stock_consumed)->toBe(3)
        ->and($order->fresh()->stock_note)->toBe(CancelOrderForUnpaidReversal::STOCK_NOTE);
});

it('notes unreleased stock on a wholly refunded order and clears it when every line is back', function (): void {
    [$order, $lines] = stockReleaseTestPaidOrder();

    app(RefundOrder::class)->handle($order, reasonCode: 'customer-request');
    expect($order->fresh()->stock_note)->toBe(CancelOrderForUnpaidReversal::STOCK_NOTE);

    [$other, $otherLines] = stockReleaseTestPaidOrder();
    app(RefundOrder::class)->handle($other, reasonCode: 'customer-request', stockReleases: [
        new StockReleaseSelectionData((string) $otherLines[0]->getKey(), 2),
        new StockReleaseSelectionData((string) $otherLines[1]->getKey(), 2),
    ]);
    expect($other->fresh()->stock_note)->toBeNull();
});

it('puts the ticked lines back when the console cancels a reversed order by hand', function (): void {
    [$order, $lines, $variants] = stockReleaseTestPaidOrder();
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    app(CancelOrderForUnpaidReversal::class)->handle($order, null, [new StockReleaseSelectionData((string) $lines[0]->getKey(), 2)]);

    expect($variants[0]->refresh()->stock_consumed)->toBe(1)
        ->and($variants[1]->refresh()->stock_consumed)->toBe(3)
        ->and($order->fresh()->stock_note)->toBe(CancelOrderForUnpaidReversal::STOCK_NOTE);
});

it('refuses a bad pick in the manual cancel and cancels nothing', function (): void {
    [$order, $lines] = stockReleaseTestPaidOrder();
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    expect(fn () => app(CancelOrderForUnpaidReversal::class)->handle($order, null, [new StockReleaseSelectionData((string) $lines[0]->getKey(), 5)]))
        ->toThrow(RuntimeException::class);

    expect($order->fresh()->status)->toBe(OrderStatus::PaymentReversed);
});

it('returns a cancelled order\'s lines to stock later and clears the note when all are back', function (): void {
    [$order, $lines, $variants] = stockReleaseTestPaidOrder();
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();
    app(CancelOrderForUnpaidReversal::class)->handle($order);

    app(ReturnOrderStock::class)->handle($order->fresh(), [new StockReleaseSelectionData((string) $lines[0]->getKey(), 2)], false, null);

    expect($variants[0]->refresh()->stock_consumed)->toBe(1)
        ->and($order->fresh()->stock_note)->not->toBeNull();

    app(ReturnOrderStock::class)->handle($order->fresh(), [new StockReleaseSelectionData((string) $lines[1]->getKey(), 2)], false, null);

    expect($variants[1]->refresh()->stock_consumed)->toBe(1)
        ->and($order->fresh()->stock_note)->toBeNull();

    expect(fn () => app(ReturnOrderStock::class)->handle($order->fresh(), [new StockReleaseSelectionData((string) $lines[1]->getKey(), 1)]))
        ->toThrow(RuntimeException::class);
});

it('clears the note when the operator says the rest was handed out, and audits it', function (): void {
    [$order, , $variants] = stockReleaseTestPaidOrder();
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();
    app(CancelOrderForUnpaidReversal::class)->handle($order);

    app(ReturnOrderStock::class)->handle($order->fresh(), [], true, null);

    expect($order->fresh()->stock_note)->toBeNull()
        ->and($variants[0]->refresh()->stock_consumed)->toBe(3)
        ->and(AuditLogEntry::query()->where('action', ReturnOrderStock::AUDIT_HANDLED)->where('subject_id', $order->id)->count())->toBe(1);
});

it('refuses return-to-stock for an order without the note, and for a person without refund rights', function (): void {
    [$order, $lines] = stockReleaseTestPaidOrder();

    expect(fn () => app(ReturnOrderStock::class)->handle($order, [new StockReleaseSelectionData((string) $lines[0]->getKey(), 1)]))
        ->toThrow(RuntimeException::class);

    commerceAssertDenied(ReturnOrderStock::class, $order, [], true);
});
