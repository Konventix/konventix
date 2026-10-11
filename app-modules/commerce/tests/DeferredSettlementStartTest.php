<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Konventix\Commerce\Actions\StartDeferredSettlement;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\OrderLineSettlementDeferred;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\ProviderLabels;
use Konventix\Commerce\Settlement\ProvidesDeferredSettlement;
use Konventix\Commerce\Settlement\ProvidesHostedCheckout;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Messaging\Actions\UpdateBrandMailSettings;
use Konventix\Messaging\Data\MailSettingsData;

/**
 * ADR-0071 points 1 and 3: starting a deferred settlement writes one
 * pending payment, sends the payer to their order, records the due day and
 * tells the other modules — once — that the order is held without money.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-09-28 10:00:00'));
});

function deferredStartAdapter(string $provider): ProvidesDeferredSettlement
{
    $adapter = app(SettlementAdapterRegistry::class)->forProvider($provider);

    expect($adapter)->toBeInstanceOf(ProvidesDeferredSettlement::class)
        ->and($adapter)->not->toBeInstanceOf(ProvidesHostedCheckout::class);

    /** @var ProvidesDeferredSettlement $adapter */
    return $adapter;
}

it('starts a bank transfer: one pending payment, the due day, the order page and the contract event', function (): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class, OrderLineSettlementDeferred::class]);
    $account = SettlementAccount::factory()->bankTransfer(10)->create();
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '119.00', 'currency' => 'EUR']);

    $redirect = deferredStartAdapter('bank_transfer')->startSettlement($account, $order);

    $payment = Payment::query()->where('order_id', $order->id)->sole();

    expect($redirect->paymentId)->toBe($payment->id)
        ->and($redirect->url)->toBe(route('commerce.mine.show', ['order' => $order->id]))
        ->and($payment->provider)->toBe('bank_transfer')
        ->and($payment->status)->toBe(PaymentStatus::Pending)
        ->and($payment->settlement_account_id)->toBe($account->id)
        ->and($payment->external_id)->toBeNull()
        ->and($payment->amount)->toBe('119.00')
        ->and($order->fresh()->settlement_due_on?->toDateString())->toBe('2026-10-08')
        ->and($order->fresh()->status)->toBe(OrderStatus::Pending);

    Event::assertDispatched(OrderSettlementDeferred::class, fn (OrderSettlementDeferred $e): bool => $e->orderId === $order->id
        && $e->brandId === $order->brand_id
        && $e->settlesType === 'registration'
        && $e->settlesId === $order->settles_id
        && $e->provider === 'bank_transfer'
        && $e->settlementAccountId === $account->id
        && $e->dueOn === '2026-10-08');
    Event::assertNotDispatched(OrderLineSettlementDeferred::class);
});

it('dates the due day by the brand\'s calendar, not the UTC day', function (string $utcNow, string $expected): void {
    $brand = $this->withBrand();
    app(UpdateBrandMailSettings::class)->handle($brand->id, new MailSettingsData(
        fromName: 'Test Brand',
        fromAddress: 'no-reply@example.test',
        replyTo: null,
        timezone: 'Europe/Berlin',
    ));
    Event::fake([OrderSettlementDeferred::class]);
    $this->travelTo(Carbon::parse($utcNow, 'UTC'));
    $account = SettlementAccount::factory()->bankTransfer(10)->create();
    $order = Order::factory()->create(['status' => OrderStatus::Pending]);

    deferredStartAdapter('bank_transfer')->startSettlement($account, $order);

    expect($order->fresh()->settlement_due_on?->toDateString())->toBe($expected);
    Event::assertDispatched(OrderSettlementDeferred::class, fn (OrderSettlementDeferred $e): bool => $e->dueOn === $expected);
})->with([
    // CEST is UTC+2 on 28.09.2026.
    '23:30 Berlin on 28.09. counts from the 28th' => ['2026-09-28 21:30:00', '2026-10-08'],
    '00:30 Berlin on 29.09. counts from the 29th, though UTC is still the 28th' => ['2026-09-28 22:30:00', '2026-10-09'],
]);

it('caps a repayment transfer\'s due day at the reversal\'s repay deadline, so the sweep never cancels before "Pay by"', function (): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class]);
    $account = SettlementAccount::factory()->bankTransfer(10)->create();
    $order = Order::factory()->create(['status' => OrderStatus::PaymentReversed]);
    PaymentReversal::factory()->create(['order_id' => $order->id, 'repay_due_on' => '2026-10-02']);

    deferredStartAdapter('bank_transfer')->startSettlement($account, $order);

    expect($order->fresh()->settlement_due_on?->toDateString())->toBe('2026-10-02');
    Event::assertDispatched(OrderSettlementDeferred::class, fn (OrderSettlementDeferred $e): bool => $e->dueOn === '2026-10-02');
});

it('keeps the payment window where it is the earlier day or the order was never reversed', function (OrderStatus $status, string $repayDueOn): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class]);
    $account = SettlementAccount::factory()->bankTransfer(10)->create();
    $order = Order::factory()->create(['status' => $status]);
    PaymentReversal::factory()->create(['order_id' => $order->id, 'repay_due_on' => $repayDueOn]);

    deferredStartAdapter('bank_transfer')->startSettlement($account, $order);

    expect($order->fresh()->settlement_due_on?->toDateString())->toBe('2026-10-08');
})->with([
    'reversed, deadline after the window' => [OrderStatus::PaymentReversed, '2026-10-20'],
    'ordinary pending order, a stray earlier reversal row is ignored' => [OrderStatus::Pending, '2026-10-02'],
]);

it('starts on site with no due day and one line event per registration line of a cart', function (): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class, OrderLineSettlementDeferred::class]);
    $account = SettlementAccount::factory()->onSite()->create();
    $order = deferredCartOrder(['product', 'registration']);
    $registrationLine = OrderLine::query()->where('order_id', $order->id)->where('settles_kind', 'registration')->sole();

    deferredStartAdapter('on_site')->startSettlement($account, $order);

    expect($order->fresh()->settlement_due_on)->toBeNull();

    Event::assertDispatched(OrderSettlementDeferred::class, fn (OrderSettlementDeferred $e): bool => $e->provider === 'on_site' && $e->dueOn === null && $e->settlesType === 'cart');
    Event::assertDispatchedTimes(OrderLineSettlementDeferred::class, 1);
    Event::assertDispatched(OrderLineSettlementDeferred::class, fn (OrderLineSettlementDeferred $e): bool => $e->kind === 'registration'
        && $e->refId === $registrationLine->settles_ref
        && $e->orderRequestKey === $order->request_key
        && $e->provider === 'on_site'
        && $e->dueOn === null);
});

it('is idempotent for the same account: a second start adds no row and no event', function (): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class]);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = Order::factory()->create(['status' => OrderStatus::Pending]);

    $first = app(StartDeferredSettlement::class)->handle($account, $order, now()->addDays(7));
    $second = app(StartDeferredSettlement::class)->handle($account, $order, now()->addDays(7));

    expect($second->id)->toBe($first->id)
        ->and(Payment::query()->where('order_id', $order->id)->count())->toBe(1);
    Event::assertDispatchedTimes(OrderSettlementDeferred::class, 1);
});

it('switches provider: the superseded deferred row expires, the new one is pending, the due day follows', function (): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class]);
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    $door = SettlementAccount::factory()->onSite()->create();
    $order = Order::factory()->create(['status' => OrderStatus::Pending]);

    deferredStartAdapter('bank_transfer')->startSettlement($transfer, $order);
    deferredStartAdapter('on_site')->startSettlement($door, $order);

    $rows = Payment::query()->where('order_id', $order->id)->orderBy('created_at')->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->provider)->toBe('bank_transfer')
        ->and($rows[0]->status)->toBe(PaymentStatus::Expired)
        ->and($rows[1]->provider)->toBe('on_site')
        ->and($rows[1]->status)->toBe(PaymentStatus::Pending)
        ->and($order->fresh()->settlement_due_on)->toBeNull()
        ->and($order->fresh()->pendingDeferredPayment()?->provider)->toBe('on_site');
    Event::assertDispatchedTimes(OrderSettlementDeferred::class, 2);
});

it('switches the other way too: on site to bank transfer expires the door row with a reason and refreshes the passed order', function (): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class]);
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    $door = SettlementAccount::factory()->onSite()->create();
    $order = Order::factory()->create(['status' => OrderStatus::Pending]);

    deferredStartAdapter('on_site')->startSettlement($door, $order);
    deferredStartAdapter('bank_transfer')->startSettlement($transfer, $order);

    $rows = Payment::query()->where('order_id', $order->id)->orderBy('created_at')->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->provider)->toBe('on_site')
        ->and($rows[0]->status)->toBe(PaymentStatus::Expired)
        ->and($rows[0]->failure_reason)->toBe('superseded')
        ->and($rows[0]->failed_at)->not->toBeNull()
        ->and($rows[1]->provider)->toBe('bank_transfer')
        ->and($rows[1]->status)->toBe(PaymentStatus::Pending)
        // The instance the caller passed already carries the new due day.
        ->and($order->settlement_due_on)->not->toBeNull()
        ->and($order->settlement_due_on->toDateString())->toBe($order->fresh()->settlement_due_on->toDateString());
});

it('accepts a payment_reversed order and refuses one that is not owed', function (): void {
    $this->withBrand();
    $account = SettlementAccount::factory()->onSite()->create();

    $reversed = Order::factory()->create(['status' => OrderStatus::PaymentReversed]);
    deferredStartAdapter('on_site')->startSettlement($account, $reversed);
    expect($reversed->pendingDeferredPayment())->not->toBeNull();

    $paid = Order::factory()->paid()->create();
    expect(fn () => deferredStartAdapter('on_site')->startSettlement($account, $paid))
        ->toThrow(RuntimeException::class);
    expect(Payment::query()->where('order_id', $paid->id)->exists())->toBeFalse();
});

it('settles through RecordPaymentSuccess when the adapter is told the order is paid, and refunds nothing', function (): void {
    $this->withBrand();
    Event::fake([OrderPaid::class]);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '35.70']);
    $adapter = deferredStartAdapter('bank_transfer');
    $adapter->startSettlement($account, $order);

    $paid = $adapter->markOrderPaid($account->id, $order, '35.70', 'EUR', 'bank_transfer');

    expect($paid->status)->toBe(OrderStatus::Paid)
        ->and(Payment::query()->where('order_id', $order->id)->sole()->status)->toBe(PaymentStatus::Succeeded)
        ->and($adapter->refund($account->id, $paid, '35.70', 'EUR'))->toBeNull();
    Event::assertDispatched(OrderPaid::class, fn (OrderPaid $e): bool => $e->orderId === $order->id && $e->settlementMethod === 'bank_transfer');
});

it('names both providers and their default buttons in the reader\'s words', function (): void {
    $this->withBrand();

    expect(ProviderLabels::labelFor('bank_transfer'))->toBe(__('Bank transfer (prepayment)'))
        ->and(ProviderLabels::labelFor('on_site'))->toBe(__('On site'));

    $door = SettlementAccount::factory()->onSite()->create(['checkout_label' => null]);
    $transfer = SettlementAccount::factory()->bankTransfer()->create(['checkout_label' => 'Vorkasse']);
    $registry = app(SettlementAdapterRegistry::class);

    expect($door->checkoutLabel($registry->forProvider('on_site')))->toBe(__('Pay at the entrance'))
        ->and($transfer->checkoutLabel($registry->forProvider('bank_transfer')))->toBe('Vorkasse');
});
