<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Commerce\Actions\IssueCreditNote;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * #92 (D2): the money numbers behind the Event dashboard's
 * `commerce/EventRevenueCard`. Helpers prefixed `stats*`.
 */
const STATS_EVENT = '01J00000000000000000000011';

function statsUrl(string $event = STATS_EVENT): string
{
    return "http://admin.commerce.test/admin/events/{$event}/commerce-stats";
}

/** An order of the event with the given state; pending ones carry a pending deferred payment. */
function statsOrder(string $gross, OrderStatus $status = OrderStatus::Paid, string $currency = 'EUR', ?string $provider = null, ?string $event = STATS_EVENT): Order
{
    $order = deferredInvoiceOrder($gross);
    $order->forceFill(['event_id' => $event, 'status' => $status, 'currency' => $currency])->save();

    if ($provider !== null) {
        deferredPendingPayment($order->refresh(), $provider);
    }

    return $order->refresh();
}

it('sums paid gross per currency, open payments per provider, and ignores everything else', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();

    statsOrder('100.00');
    statsOrder('50.50');
    statsOrder('20.00', currency: 'CHF');
    $refunded = statsOrder('40.00', OrderStatus::Refunded);
    statsOrder('30.00', OrderStatus::Pending, provider: SettlementAccount::PROVIDER_BANK_TRANSFER);
    statsOrder('12.00', OrderStatus::Pending, provider: SettlementAccount::PROVIDER_BANK_TRANSFER);
    statsOrder('7.00', OrderStatus::Pending, provider: SettlementAccount::PROVIDER_ON_SITE);
    // Not counted: pending without a deferred payment, cancelled, other event, no event, other brand.
    statsOrder('900.00', OrderStatus::Pending);
    statsOrder('900.00', OrderStatus::Cancelled, provider: SettlementAccount::PROVIDER_ON_SITE);
    statsOrder('900.00', event: '01J00000000000000000000012');
    statsOrder('900.00', event: null);
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
    $strangers = statsOrder('900.00');
    $strangers->forceFill(['brand_id' => $foreign->id])->save();

    CreditNote::factory()->create(['order_id' => $refunded->id, 'total_gross' => '40.00', 'currency' => 'EUR']);

    // A reversed order that waits for money again, with and without a pending deferred row.
    statsOrder('15.00', OrderStatus::PaymentReversed);
    statsOrder('8.00', OrderStatus::PaymentReversed, provider: SettlementAccount::PROVIDER_ON_SITE);

    $response = $this->actingAs($admin)->getJson(statsUrl())->assertOk();
    $paid = collect($response->json('paid'))->keyBy('currency');
    $open = collect($response->json('open'))->keyBy(fn (array $row): string => $row['provider'].'|'.$row['currency']);

    expect($response->json('paid'))->toHaveCount(2)
        ->and((float) $paid['EUR']['gross'])->toBe(190.5)
        ->and($paid['EUR']['count'])->toBe(3)
        ->and((float) $paid['EUR']['refunded'])->toBe(40.0)
        ->and((float) $paid['CHF']['gross'])->toBe(20.0)
        ->and((float) $paid['CHF']['refunded'])->toBe(0.0)
        ->and($open)->toHaveCount(2)
        ->and($open['bank_transfer|EUR']['count'])->toBe(2)
        ->and((float) $open['bank_transfer|EUR']['gross'])->toBe(42.0)
        // The reversed order with a pending on-site row is an open on-site payment, counted once.
        ->and($open['on_site|EUR']['count'])->toBe(2)
        ->and((float) $open['on_site|EUR']['gross'])->toBe(15.0)
        ->and($response->json('reversed'))->toHaveCount(1)
        ->and($response->json('reversed.0.count'))->toBe(1)
        ->and((float) $response->json('reversed.0.gross'))->toBe(15.0)
        ->and($response->json('canBook'))->toBeTrue();
});

it('does not count a cancellation credit note as refunded money', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();

    statsOrder('100.00');
    $cancelled = statsOrder('40.00', OrderStatus::Cancelled);
    $other = statsOrder('25.00', OrderStatus::Cancelled, currency: 'CHF');
    $refunded = statsOrder('30.00', OrderStatus::Refunded);

    foreach ([$cancelled, $other] as $order) {
        CreditNote::factory()->create(['order_id' => $order->id, 'total_gross' => $order->total_gross, 'currency' => $order->currency, 'reason_code' => IssueCreditNote::REASON_CANCELLATION]);
    }

    CreditNote::factory()->create(['order_id' => $refunded->id, 'total_gross' => '30.00', 'currency' => 'EUR']);

    $response = $this->actingAs($admin)->getJson(statsUrl())->assertOk();
    $paid = collect($response->json('paid'))->keyBy('currency');

    expect($response->json('paid'))->toHaveCount(1)
        ->and((float) $paid['EUR']['refunded'])->toBe(30.0);
});

it('reads empty for an event without orders', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();

    $this->actingAs($admin)->getJson(statsUrl((string) Str::ulid()))
        ->assertOk()
        ->assertJson(['paid' => [], 'open' => [], 'reversed' => []]);
});

it('forbids an account without the view-orders capability, and offers the cash desk only with the booking one', function (): void {
    $this->withBrand();
    statsOrder('10.00');

    [, $noOrders] = commerceOperator(['platform.access-admin', 'commerce.book-manual-payment']);
    $this->actingAs($noOrders)->getJson(statsUrl())->assertForbidden();
});

it('hides the cash desk link from an account that cannot book payments', function (): void {
    [, $viewer] = commerceOperator(['platform.access-admin', 'commerce.view-orders']);
    $this->withBrand();
    statsOrder('10.00');

    $this->actingAs($viewer)->getJson(statsUrl())
        ->assertOk()
        ->assertJson(['canBook' => false]);
});
