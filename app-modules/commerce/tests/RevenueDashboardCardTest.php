<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Queries\RevenueQuery;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Commerce's revenue card (step-5 §6, R71): paid and refunded per bucket and
 * currency, totals paid / refunded / open, never summed across currencies.
 * The clock stands at 2026-10-17 12:00 UTC (14:00 in Berlin).
 */
function revenueCardUrl(string $query = 'period=30d'): string
{
    return 'http://admin.dash-revenue.test/admin/dashboard/commerce/revenue?'.$query;
}

function revenueOrder(Brand $brand, OrderStatus $status = OrderStatus::Paid, string $currency = 'EUR'): Order
{
    $order = Order::factory()->make(['status' => $status, 'currency' => $currency]);
    $order->brand_id = $brand->getKey();
    $order->save();

    return $order;
}

function revenuePayment(Brand $brand, string $amount, string $currency, PaymentStatus $status, ?string $at, string $provider = 'stripe', ?Order $order = null): Payment
{
    $payment = Payment::factory()->make([
        'order_id' => ($order ?? revenueOrder($brand, currency: $currency))->getKey(),
        'provider' => $provider,
        'status' => $status,
        'amount' => $amount,
        'currency' => $currency,
        'received_at' => $at === null ? null : CarbonImmutable::parse($at, 'UTC'),
    ]);
    $payment->brand_id = $brand->getKey();
    $payment->save();

    return $payment;
}

function revenuePaid(Brand $brand, string $amount, string $currency, string $at): Payment
{
    return revenuePayment($brand, $amount, $currency, PaymentStatus::Succeeded, $at);
}

function revenueRefund(Brand $brand, string $gross, string $currency, string $at): CreditNote
{
    $note = CreditNote::factory()->make([
        'order_id' => revenueOrder($brand, currency: $currency)->getKey(),
        'total_gross' => $gross,
        'currency' => $currency,
        'issued_on' => CarbonImmutable::parse($at, 'UTC'),
    ]);
    $note->brand_id = $brand->getKey();
    $note->save();

    return $note;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
});

it('sums paid money per currency and never across currencies', function (): void {
    [$operator, $reader] = dashboardConsoleOperator(['commerce.view-invoices'], 'admin.dash-revenue.test');
    $eur = Brand::factory()->create(['operator_id' => $operator->getKey(), 'currency' => 'EUR']);
    $chf = Brand::factory()->create(['operator_id' => $operator->getKey(), 'currency' => 'CHF']);
    revenuePaid($eur, '15.00', 'EUR', '2026-10-16 10:00:00');
    revenuePaid($eur, '5.50', 'EUR', '2026-10-15 10:00:00');
    revenuePaid($chf, '20.00', 'CHF', '2026-10-16 10:00:00');
    revenuePaid($eur, '99.00', 'EUR', '2026-07-01 10:00:00'); // before the period

    $currencies = collect(dashboardCardResponse($reader, revenueCardUrl())->assertOk()->json('currencies'))->keyBy('currency');

    expect($currencies->keys()->sort()->values()->all())->toBe(['CHF', 'EUR'])
        ->and($currencies['EUR']['totalPaid'])->toBe('20.50')
        ->and($currencies['CHF']['totalPaid'])->toBe('20.00');
});

it('puts a refund on its issue day in the brand\'s zone', function (): void {
    [$operator, $reader] = dashboardConsoleOperator(['commerce.view-invoices'], 'admin.dash-revenue.test');
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'currency' => 'EUR']);
    BrandMailSettings::factory()->create(['brand_id' => $brand->getKey(), 'timezone' => 'Europe/Berlin']);
    // 22:30 UTC on the 15th is 00:30 on the 16th in Berlin.
    revenueRefund($brand, '7.00', 'EUR', '2026-10-15 22:30:00');

    $response = dashboardCardResponse($reader, revenueCardUrl(), [ConsoleSelection::SESSION_BRAND => $brand->getKey()])->assertOk();
    $eur = collect($response->json('currencies'))->firstWhere('currency', 'EUR');
    $buckets = $response->json('buckets');

    expect($eur['totalRefunded'])->toBe('7.00')
        ->and($eur['refunded'][array_search('2026-10-16', $buckets, true)])->toEqual(7)
        ->and($eur['refunded'][array_search('2026-10-15', $buckets, true)])->toEqual(0);
});

it('counts open money as today\'s outstanding deferred payments, not the period\'s', function (): void {
    [$operator, $reader] = dashboardConsoleOperator(['commerce.view-invoices'], 'admin.dash-revenue.test');
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'currency' => 'EUR']);
    $bank = SettlementAccount::PROVIDER_BANK_TRANSFER;
    revenuePayment($brand, '30.00', 'EUR', PaymentStatus::Pending, null, $bank, revenueOrder($brand, OrderStatus::Pending));
    revenuePayment($brand, '12.00', 'EUR', PaymentStatus::Pending, null, $bank, revenueOrder($brand, OrderStatus::PaymentReversed));
    revenuePayment($brand, '40.00', 'EUR', PaymentStatus::Pending, null, $bank, revenueOrder($brand, OrderStatus::Cancelled)); // not waiting for anyone
    revenuePayment($brand, '50.00', 'EUR', PaymentStatus::Pending, null, 'stripe', revenueOrder($brand, OrderStatus::Pending)); // hosted checkout, not deferred
    revenuePayment($brand, '60.00', 'EUR', PaymentStatus::Succeeded, '2026-10-16 10:00:00', $bank, revenueOrder($brand, OrderStatus::Paid));

    $eur = collect(dashboardCardResponse($reader, revenueCardUrl('period=7d'))->assertOk()->json('currencies'))->firstWhere('currency', 'EUR');

    expect($eur['open'])->toBe('42.00')
        ->and($eur['totalPaid'])->toBe('60.00')
        ->and($eur['breakdown'][0]['open'])->toBe('42.00');
});

it('offers the card only with view-invoices and refuses the figures without it', function (): void {
    Log::spy();
    [, $other] = dashboardConsoleOperator(['commerce.view-orders'], 'admin.dash-revenue.test');

    dashboardCardResponse($other, revenueCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(RevenueQuery::class);
});

it('shows a brand user only their brand', function (): void {
    [$operator] = dashboardConsoleOperator([], 'admin.dash-revenue.test');
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Mine', 'currency' => 'EUR']);
    $sibling = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Sibling', 'currency' => 'EUR']);
    revenuePaid($mine, '10.00', 'EUR', '2026-10-16 10:00:00');
    revenuePaid($sibling, '90.00', 'EUR', '2026-10-16 10:00:00');
    $user = brandConsoleUser($mine, ['platform.access-admin', 'commerce.view-invoices']);

    $eur = collect(dashboardCardResponse($user, revenueCardUrl())->assertOk()->json('currencies'))->firstWhere('currency', 'EUR');

    expect($eur['totalPaid'])->toBe('10.00')
        ->and(collect($eur['breakdown'])->pluck('brandName')->all())->toBe(['Mine']);
});

it('reads nothing for a person whose console scope is not resolved', function (): void {
    $brand = Brand::factory()->create();
    revenuePaid($brand, '10.00', 'EUR', '2026-10-16 10:00:00');
    $user = User::factory()->create();

    expect((new RevenueQuery)->for(Actor::fromPrincipal($user), [$brand->getKey()])->count())->toBe(0)
        ->and((new RevenueQuery)->for(Actor::system('test:revenue'), [$brand->getKey()])->count())->toBe(1);
});
