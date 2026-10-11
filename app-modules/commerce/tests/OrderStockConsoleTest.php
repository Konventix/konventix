<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Commerce\Actions\CancelOrderForUnpaidReversal;
use Konventix\Commerce\Actions\ReturnOrderStock;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Platform\Models\Brand;

/**
 * #190 console routes: the manual "cancel reversed order" with per-line stock
 * ticks (OrderStockDialog, mode cancel) and `admin.orders.return-stock`
 * (mode return). The Actions are pinned by StockReleaseOnPaidCancellationTest;
 * this is the HTTP half: wiring, the `order` error key, authorisation, brand.
 *
 * Helpers are prefixed `orderStockConsole`: Pest helpers are process-global.
 *
 * @return array{0: Order, 1: list<OrderLine>, 2: list<ProductVariant>}
 */
function orderStockConsolePaidOrder(?string $brandId = null): array
{
    $order = Order::factory()->paid()->create(array_filter([
        'brand_id' => $brandId,
        'settles_type' => 'cart',
        'settles_id' => (string) Str::ulid(),
    ]));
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

/** A cancelled paid order carrying the "stock not released" note. */
function orderStockConsoleCancelledOrder(?string $brandId = null): array
{
    [$order, $lines, $variants] = orderStockConsolePaidOrder($brandId);
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();
    app(CancelOrderForUnpaidReversal::class)->handle($order);

    return [$order->fresh(), $lines, $variants];
}

/** @return list<string> */
function orderStockConsolePermissions(): array
{
    return ['platform.access-admin', 'commerce.view-orders', 'commerce.book-manual-payment', 'commerce.issue-refunds'];
}

it('cancels a reversed order by hand and releases exactly the ticked lines', function (): void {
    [, $admin] = commerceOperator(orderStockConsolePermissions());
    $this->withBrand();
    [$order, $lines, $variants] = orderStockConsolePaidOrder();
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    $this->actingAs($admin)
        ->post("http://admin.commerce.test/admin/orders/{$order->id}/cancel-reversed", [
            'stockReleases' => [['orderLineId' => (string) $lines[0]->getKey(), 'quantity' => 2]],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($variants[0]->refresh()->stock_consumed)->toBe(1)
        ->and($variants[1]->refresh()->stock_consumed)->toBe(3)
        ->and($lines[0]->refresh()->stock_released)->toBe(2)
        ->and($lines[1]->refresh()->stock_released)->toBe(0)
        ->and($order->stock_note)->not->toBeNull();
});

it('cancels by hand with no ticks, releasing nothing and keeping the note', function (): void {
    [, $admin] = commerceOperator(orderStockConsolePermissions());
    $this->withBrand();
    [$order, , $variants] = orderStockConsolePaidOrder();
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    $this->actingAs($admin)
        ->post("http://admin.commerce.test/admin/orders/{$order->id}/cancel-reversed", ['stockReleases' => []])
        ->assertRedirect();

    expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($variants[0]->refresh()->stock_consumed)->toBe(3)
        ->and($variants[1]->refresh()->stock_consumed)->toBe(3)
        ->and($order->stock_note)->not->toBeNull();
});

it('422s a manual cancel that ticks a line of another order, under the order key, and cancels nothing', function (): void {
    [, $admin] = commerceOperator(orderStockConsolePermissions());
    $this->withBrand();
    [$order, , $variants] = orderStockConsolePaidOrder();
    [, $foreignLines] = orderStockConsolePaidOrder();
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    $this->actingAs($admin)
        ->postJson("http://admin.commerce.test/admin/orders/{$order->id}/cancel-reversed", [
            'stockReleases' => [['orderLineId' => (string) $foreignLines[0]->getKey(), 'quantity' => 1]],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['order']);

    expect($order->refresh()->status)->toBe(OrderStatus::PaymentReversed)
        ->and($variants[0]->refresh()->stock_consumed)->toBe(3);
});

it('returns exactly the ticked lines to stock on a cancelled order', function (): void {
    [, $admin] = commerceOperator(orderStockConsolePermissions());
    $this->withBrand();
    [$order, $lines, $variants] = orderStockConsoleCancelledOrder();

    $this->actingAs($admin)
        ->post("http://admin.commerce.test/admin/orders/{$order->id}/return-stock", [
            'stockReleases' => [['orderLineId' => (string) $lines[1]->getKey(), 'quantity' => 2]],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($variants[0]->refresh()->stock_consumed)->toBe(3)
        ->and($variants[1]->refresh()->stock_consumed)->toBe(1)
        ->and($lines[1]->refresh()->stock_released)->toBe(2)
        ->and($order->refresh()->stock_note)->not->toBeNull();
});

it('clears the stock note when the rest was handed out, releasing nothing', function (): void {
    [, $admin] = commerceOperator(orderStockConsolePermissions());
    $this->withBrand();
    [$order, , $variants] = orderStockConsoleCancelledOrder();

    $this->actingAs($admin)
        ->post("http://admin.commerce.test/admin/orders/{$order->id}/return-stock", ['handedOut' => true])
        ->assertRedirect();

    expect($order->refresh()->stock_note)->toBeNull()
        ->and($variants[0]->refresh()->stock_consumed)->toBe(3)
        ->and(AuditLogEntry::query()->where('action', ReturnOrderStock::AUDIT_HANDLED)->where('subject_id', $order->id)->count())->toBe(1);
});

it('422s return-to-stock with a foreign line id under the order key, releasing nothing', function (): void {
    [, $admin] = commerceOperator(orderStockConsolePermissions());
    $this->withBrand();
    [$order, , $variants] = orderStockConsoleCancelledOrder();
    [, $foreignLines] = orderStockConsolePaidOrder();

    $this->actingAs($admin)
        ->postJson("http://admin.commerce.test/admin/orders/{$order->id}/return-stock", [
            'stockReleases' => [['orderLineId' => (string) $foreignLines[0]->getKey(), 'quantity' => 1]],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['order']);

    expect($variants[0]->refresh()->stock_consumed)->toBe(3)
        ->and($order->refresh()->stock_note)->not->toBeNull();
});

it('422s return-to-stock with neither a line nor handed-out', function (): void {
    [, $admin] = commerceOperator(orderStockConsolePermissions());
    $this->withBrand();
    [$order] = orderStockConsoleCancelledOrder();

    $this->actingAs($admin)
        ->postJson("http://admin.commerce.test/admin/orders/{$order->id}/return-stock", [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['order']);
});

it('treats a JSON null stockReleases as an empty list, never a 500', function (): void {
    [, $admin] = commerceOperator(orderStockConsolePermissions());
    $this->withBrand();
    [$order, , $variants] = orderStockConsoleCancelledOrder();

    $this->actingAs($admin)
        ->postJson("http://admin.commerce.test/admin/orders/{$order->id}/return-stock", ['stockReleases' => null])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['order']);

    $this->actingAs($admin)
        ->postJson("http://admin.commerce.test/admin/orders/{$order->id}/return-stock", ['stockReleases' => null, 'handedOut' => true])
        ->assertRedirect();

    expect($order->refresh()->stock_note)->toBeNull()
        ->and($variants[0]->refresh()->stock_consumed)->toBe(3);
});

it('records the remaining unreleased lines in the handed-out audit entry', function (): void {
    [, $admin] = commerceOperator(orderStockConsolePermissions());
    $this->withBrand();
    [$order, $lines] = orderStockConsoleCancelledOrder();

    $this->actingAs($admin)
        ->post("http://admin.commerce.test/admin/orders/{$order->id}/return-stock", [
            'stockReleases' => [['orderLineId' => (string) $lines[0]->getKey(), 'quantity' => 2]],
            'handedOut' => true,
        ])
        ->assertRedirect();

    $entry = AuditLogEntry::query()->where('action', ReturnOrderStock::AUDIT_HANDLED)->where('subject_id', $order->id)->firstOrFail();

    expect(json_encode($entry->context))->toContain((string) $lines[1]->getKey())->not->toContain((string) $lines[0]->getKey());
});

it('403s return-to-stock without the issue-refunds capability', function (): void {
    [, $admin] = commerceOperator(['platform.access-admin', 'commerce.view-orders', 'commerce.book-manual-payment']);
    $this->withBrand();
    [$order, $lines, $variants] = orderStockConsoleCancelledOrder();

    $this->actingAs($admin)
        ->post("http://admin.commerce.test/admin/orders/{$order->id}/return-stock", [
            'stockReleases' => [['orderLineId' => (string) $lines[0]->getKey(), 'quantity' => 2]],
        ])
        ->assertForbidden();

    expect($variants[0]->refresh()->stock_consumed)->toBe(3)
        ->and($order->refresh()->stock_note)->not->toBeNull();
});

it('404s return-to-stock for another brand\'s order', function (): void {
    [$operator] = commerceOperator();
    $this->withBrand();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'stk-a', 'name' => 'Brand A']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'stk-b', 'name' => 'Brand B']);
    [$theirs, $lines, $variants] = orderStockConsoleCancelledOrder($b->getKey());
    $user = brandConsoleUser($a, orderStockConsolePermissions());

    $this->actingAs($user)
        ->post("http://admin.commerce.test/admin/orders/{$theirs->id}/return-stock", [
            'stockReleases' => [['orderLineId' => (string) $lines[0]->getKey(), 'quantity' => 2]],
        ])
        ->assertNotFound();

    expect($variants[0]->refresh()->stock_consumed)->toBe(3);
});
