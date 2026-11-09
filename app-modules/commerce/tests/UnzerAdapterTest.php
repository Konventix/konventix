<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\ReversalKind;
use Konventix\Commerce\Enums\ReversalStatus;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\PaymentAttemptAbandoned;
use Konventix\Commerce\Events\PaymentFailed;
use Konventix\Commerce\Events\PaymentReversed;
use Konventix\Commerce\Exceptions\ProviderRefusedRefundException;
use Konventix\Commerce\Exceptions\RefundOutcomeUnclearException;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\Unzer\SdkUnzerApi;
use Konventix\Commerce\Settlement\Unzer\UnzerApi;
use Konventix\Commerce\Settlement\Unzer\UnzerPaymentSnapshot;
use Konventix\Commerce\Settlement\Unzer\UnzerPaypageSnapshot;
use Konventix\Commerce\Settlement\Unzer\UnzerServerFailure;
use Konventix\Commerce\Settlement\Unzer\UnzerSettlementAdapter;
use UnzerSDK\Exceptions\UnzerApiException;

/**
 * Unzer adapter + account-level fetch-back webhook (ADR-0039) against a
 * fake of the `UnzerApi` seam — no SDK call leaves the process.
 */
final class UnzerAdapterTestFakeApi implements UnzerApi
{
    /** @var list<array{amount: float, currency: string, orderId: string, returnUrl: string, privateKey: string}> */
    public array $paypages = [];

    /** @var list<array{paymentId: string, privateKey: string}> */
    public array $fetches = [];

    /** @var list<array{paymentId: string, amount: float, privateKey: string}> */
    public array $refunds = [];

    public string $fetchState = 'completed';

    public ?string $fetchOrderId = null;

    /** @var list<array{id: string, amount: string, currency: string, date: ?string}> */
    public array $fetchChargebacks = [];

    public function createPaypage(
        float $amount,
        string $currency,
        string $orderId,
        string $returnUrl,
        string $privateKey,
    ): UnzerPaypageSnapshot {
        $this->paypages[] = [
            'amount' => $amount, 'currency' => $currency, 'orderId' => $orderId,
            'returnUrl' => $returnUrl, 'privateKey' => $privateKey,
        ];

        return new UnzerPaypageSnapshot(
            id: 'ppg_fake_'.count($this->paypages),
            redirectUrl: 'https://paypage.unzer.test/pay/fake',
        );
    }

    public function fetchPayment(string $paymentId, string $privateKey): UnzerPaymentSnapshot
    {
        $this->fetches[] = ['paymentId' => $paymentId, 'privateKey' => $privateKey];

        return new UnzerPaymentSnapshot(
            id: $paymentId,
            state: $this->fetchState,
            orderId: $this->fetchOrderId,
            chargebacks: $this->fetchChargebacks,
        );
    }

    /** @var list<array{orderId: string, privateKey: string}> */
    public array $orderIdFetches = [];

    /**
     * Whether Unzer holds a payment for the order id at all (#191): a
     * Paypage nobody has paid answers `API.310.100.003`, which the seam
     * translates to null.
     */
    public bool $hasPaymentForOrderId = true;

    public function fetchPaymentByOrderId(string $orderId, string $privateKey): ?UnzerPaymentSnapshot
    {
        $this->orderIdFetches[] = ['orderId' => $orderId, 'privateKey' => $privateKey];

        if (! $this->hasPaymentForOrderId) {
            return null;
        }

        return new UnzerPaymentSnapshot(
            id: 's-pay-for-'.$orderId,
            state: $this->fetchState,
            orderId: $orderId,
            chargebacks: $this->fetchChargebacks,
        );
    }

    public bool $refuseRefund = false;

    /** The refusal is a curl error or an empty answer: no Unzer error code (#744). */
    public bool $transportFailure = false;

    /** Unzer failed on its side with an error body: the SDK hid the HTTP status, `SdkUnzerApi` reports it (#749). */
    public bool $serverFailure = false;

    public function refundPayment(string $paymentId, float $amount, string $privateKey): string
    {
        if ($this->serverFailure) {
            throw new UnzerServerFailure(503, new UnzerApiException('Unavailable', '', 'API.000.000.999'));
        }

        if ($this->refuseRefund) {
            // What Unzer's answer carries: its error code. A transport failure has none (#744).
            throw $this->transportFailure
                ? new UnzerApiException('Timeout: The Payment API seems to be not available at the moment!')
                : new UnzerApiException(
                    merchantMessage: 'The charge has already been cancelled in full.',
                    clientMessage: 'Your payment could not be cancelled.',
                    code: 'API.340.100.007',
                );
        }

        $this->refunds[] = ['paymentId' => $paymentId, 'amount' => $amount, 'privateKey' => $privateKey];

        return 'chg_unzer_fake';
    }

    public function registerWebhook(string $url, string $privateKey): void {}
}

function unzerAdapterTestSetup(): array
{
    test()->withBrand();

    $account = SettlementAccount::factory()->create([
        'provider' => SettlementAccount::PROVIDER_UNZER,
        'provider_account_id' => null,
        'credentials' => ['private_key' => 's-priv-fake'],
    ]);

    $order = Order::factory()->create([
        'status' => OrderStatus::Pending,
        'total_gross' => '119.00',
        'currency' => 'EUR',
    ]);

    $fake = new UnzerAdapterTestFakeApi;
    app()->instance(UnzerApi::class, $fake);

    return [$account, $order, $fake];
}

it('starts a Paypage checkout stamped with our payment ULID as orderId', function (): void {
    [$account, $order, $fake] = unzerAdapterTestSetup();

    $redirect = app(UnzerSettlementAdapter::class)->startCheckout($account, $order, 'https://brand.test/return');

    expect($redirect->url)->toBe('https://paypage.unzer.test/pay/fake');

    $payment = Payment::withoutBrandScope()->findOrFail($redirect->paymentId);
    expect($payment->external_id)->toBe('ppg_fake_1')
        ->and($payment->status)->toBe(PaymentStatus::Pending);

    expect($fake->paypages)->toHaveCount(1)
        ->and($fake->paypages[0]['amount'])->toBe(119.00)
        ->and($fake->paypages[0]['currency'])->toBe('EUR')
        // The correlation key an account-level webhook reads back.
        ->and($fake->paypages[0]['orderId'])->toBe($payment->id)
        ->and($fake->paypages[0]['privateKey'])->toBe('s-priv-fake');
});

it('refuses to start a checkout on an account without an Unzer key', function (): void {
    [, $order] = unzerAdapterTestSetup();

    $keyless = SettlementAccount::factory()->disconnected()->create([
        'provider' => SettlementAccount::PROVIDER_UNZER,
        'credentials' => null,
    ]);

    expect(fn () => app(UnzerSettlementAdapter::class)->startCheckout($keyless, $order, 'https://brand.test/return'))
        ->toThrow(RuntimeException::class, 'not a connected Unzer account');
});

it('settles via the account webhook when the fetched payment completed', function (): void {
    [$account, $order, $fake] = unzerAdapterTestSetup();

    $redirect = app(UnzerSettlementAdapter::class)->startCheckout($account, $order, 'https://brand.test/return');

    $fake->fetchState = 'completed';
    $fake->fetchOrderId = $redirect->paymentId;

    Event::fake([OrderPaid::class]);

    test()->post('/api/commerce/webhooks/unzer/'.$account->id, ['paymentId' => 's-pay-1'])
        ->assertOk();

    $payment = Payment::withoutBrandScope()->findOrFail($redirect->paymentId);
    expect($payment->status)->toBe(PaymentStatus::Succeeded)
        // The refundable money identifier is the payment, not the Paypage.
        ->and($payment->provider_transaction_id)->toBe('s-pay-1')
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid);

    Event::assertDispatched(OrderPaid::class, fn (OrderPaid $e): bool => $e->settlementMethod === 'unzer');
});

it('closes the payment as an abandoned attempt when the fetched payment is canceled', function (): void {
    [$account, $order, $fake] = unzerAdapterTestSetup();

    $redirect = app(UnzerSettlementAdapter::class)->startCheckout($account, $order, 'https://brand.test/return');

    $fake->fetchState = 'canceled';
    $fake->fetchOrderId = $redirect->paymentId;

    test()->post('/api/commerce/webhooks/unzer/'.$account->id, ['paymentId' => 's-pay-1'])
        ->assertOk();

    // D-CHK-02: the payer cancelling at the Paypage is an abandoned
    // attempt, not a failed payment.
    $payment = Payment::withoutBrandScope()->findOrFail($redirect->paymentId);
    expect($payment->status)->toBe(PaymentStatus::Expired)
        ->and($payment->failure_reason)->toBe('canceled')
        ->and($order->refresh()->status)->toBe(OrderStatus::Pending);
});

it('decides nothing from a pending fetch or a foreign orderId', function (): void {
    [$account, $order, $fake] = unzerAdapterTestSetup();

    $redirect = app(UnzerSettlementAdapter::class)->startCheckout($account, $order, 'https://brand.test/return');

    // Still pending on Unzer's side: no transition.
    $fake->fetchState = 'pending';
    $fake->fetchOrderId = $redirect->paymentId;
    test()->post('/api/commerce/webhooks/unzer/'.$account->id, ['paymentId' => 's-pay-1'])->assertOk();

    expect(Payment::withoutBrandScope()->findOrFail($redirect->paymentId)->status)->toBe(PaymentStatus::Pending);

    // Completed, but for an orderId that is not ours: no transition either.
    $fake->fetchState = 'completed';
    $fake->fetchOrderId = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
    test()->post('/api/commerce/webhooks/unzer/'.$account->id, ['paymentId' => 's-pay-2'])->assertOk();

    expect(Payment::withoutBrandScope()->findOrFail($redirect->paymentId)->status)->toBe(PaymentStatus::Pending)
        ->and($order->refresh()->status)->toBe(OrderStatus::Pending);
});

it('acknowledges an unknown account without touching the API', function (): void {
    [, , $fake] = unzerAdapterTestSetup();

    test()->post('/api/commerce/webhooks/unzer/01ARZ3NDEKTSV4RRFFQ69G5FAV', ['paymentId' => 's-pay-1'])
        ->assertOk();

    expect($fake->fetches)->toBe([]);
});

it('refunds through the brand key against the recorded Unzer payment', function (): void {
    [$account, $order, $fake] = unzerAdapterTestSetup();

    Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_UNZER,
        'settlement_account_id' => $account->id,
        'external_id' => 'ppg_fake_1',
        'provider_transaction_id' => 's-pay-9',
        'amount' => '119.00',
        'currency' => 'EUR',
    ]);

    app(UnzerSettlementAdapter::class)->refund($account->id, $order, '119.00', 'EUR');

    expect($fake->refunds)->toHaveCount(1)
        ->and($fake->refunds[0]['paymentId'])->toBe('s-pay-9')
        ->and($fake->refunds[0]['amount'])->toBe(119.00)
        ->and($fake->refunds[0]['privateKey'])->toBe('s-priv-fake');
});

/**
 * #236 fix round 1, review finding 5: `UnzerSDK\Exceptions\UnzerApiException`
 * extends `Exception`, so a cancellation Unzer refuses used to reach the
 * console as a 500. The merchant message is the one written for an operator;
 * the client message is for the payer and never leaves the adapter.
 */
it('translates a refusal from the Unzer SDK into a provider refusal (#236)', function (): void {
    [$account, $order, $fake] = unzerAdapterTestSetup();

    Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_UNZER,
        'settlement_account_id' => $account->id,
        'external_id' => 'ppg_fake_1',
        'provider_transaction_id' => 's-pay-9',
        'amount' => '119.00',
        'currency' => 'EUR',
    ]);

    $fake->refuseRefund = true;

    expect(fn () => app(UnzerSettlementAdapter::class)->refund($account->id, $order, '119.00', 'EUR'))
        ->toThrow(ProviderRefusedRefundException::class, 'already been cancelled in full');
});

/**
 * #744: the SDK raises `UnzerApiException` for a timeout or an empty answer too.
 * Those carry no Unzer error code, and the cancellation may have been carried
 * out before the answer was lost: not a refusal.
 */
it('does not call a lost Unzer answer a refusal (#744)', function (): void {
    [$account, $order, $fake] = unzerAdapterTestSetup();

    Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_UNZER,
        'settlement_account_id' => $account->id,
        'external_id' => 'ppg_fake_1',
        'provider_transaction_id' => 's-pay-9',
        'amount' => '119.00',
        'currency' => 'EUR',
    ]);

    $fake->refuseRefund = true;
    $fake->transportFailure = true;

    expect(fn () => app(UnzerSettlementAdapter::class)->refund($account->id, $order, '119.00', 'EUR'))
        ->toThrow(RefundOutcomeUnclearException::class);
});

/**
 * #749: a server failure Unzer answers with an error body is not a refusal either.
 */
it('does not call an Unzer server failure a refusal (#749)', function (): void {
    [$account, $order, $fake] = unzerAdapterTestSetup();

    Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_UNZER,
        'settlement_account_id' => $account->id,
        'external_id' => 'ppg_fake_1',
        'provider_transaction_id' => 's-pay-9',
        'amount' => '119.00',
        'currency' => 'EUR',
    ]);

    $fake->serverFailure = true;

    expect(fn () => app(UnzerSettlementAdapter::class)->refund($account->id, $order, '119.00', 'EUR'))
        ->toThrow(RefundOutcomeUnclearException::class);
});

/** The mapping from what the SDK raised and the status the adapter saw (#749); off by default, and 4xx is always a refusal. */
it('maps an Unzer failure by its HTTP status only when the switch is on', function (?int $status, bool $on, bool $unclear): void {
    $sdk = new UnzerApiException('Boom', '', 'API.340.100.007');

    $mapped = SdkUnzerApi::classifyRefundFailure($sdk, $status, $on);

    expect($mapped instanceof UnzerServerFailure)->toBe($unclear)
        ->and($unclear ? $mapped->getPrevious() : $mapped)->toBe($sdk);
})->with([
    'off, 503' => [503, false, false],
    'on, 503' => [503, true, true],
    'on, 500' => [500, true, true],
    'on, 408' => [408, true, true],
    'on, 409 stays a refusal' => [409, true, false],
    'on, 400 stays a refusal' => [400, true, false],
    'on, status unknown' => [null, true, false],
]);

/**
 * The reversal half of the same account-level fetch-back (ADR-0057
 * point 7): state `chargeback` on a settled payment is no longer a code
 * comment.
 */
it('records an Unzer chargeback on a settled payment', function (): void {
    [$account, $order, $fake] = unzerAdapterTestSetup();

    $redirect = app(UnzerSettlementAdapter::class)->startCheckout($account, $order, 'https://brand.test/return');

    $fake->fetchState = 'completed';
    $fake->fetchOrderId = $redirect->paymentId;
    test()->post('/api/commerce/webhooks/unzer/'.$account->id, ['paymentId' => 's-pay-1'])->assertOk();

    $fake->fetchState = 'chargeback';
    $fake->fetchChargebacks = [[
        'id' => 's-cbk-1',
        'amount' => '119.00',
        'currency' => 'EUR',
        'date' => '2026-09-07 09:00:00',
    ]];

    Event::fake([PaymentReversed::class]);

    test()->post('/api/commerce/webhooks/unzer/'.$account->id, ['paymentId' => 's-pay-1'])->assertOk();

    $reversal = PaymentReversal::withoutBrandScope()->sole();

    expect($reversal->kind)->toBe(ReversalKind::Return)
        ->and($reversal->status)->toBe(ReversalStatus::Final)
        ->and($reversal->provider_reference)->toBe('s-cbk-1')
        ->and((string) $reversal->amount)->toBe('119.00')
        ->and($order->refresh()->status)->toBe(OrderStatus::PaymentReversed)
        ->and(Payment::withoutBrandScope()->findOrFail($redirect->paymentId)->status)
        ->toBe(PaymentStatus::Reversed);

    Event::assertDispatched(PaymentReversed::class, fn (PaymentReversed $e): bool => $e->kind === 'return');

    // Unzer notifies per account and repeats; the chargeback converges.
    test()->post('/api/commerce/webhooks/unzer/'.$account->id, ['paymentId' => 's-pay-1'])->assertOk();

    expect(PaymentReversal::withoutBrandScope()->count())->toBe(1);
});

it('raises an abandoned attempt, never a failure, when the payer cancels at the Paypage (D-CHK-02)', function (): void {
    [$account, $order, $fake] = unzerAdapterTestSetup();

    Event::fake([PaymentFailed::class, PaymentAttemptAbandoned::class]);

    $redirect = app(UnzerSettlementAdapter::class)->startCheckout($account, $order, 'https://brand.test/return');
    $fake->fetchState = 'canceled';
    $fake->fetchOrderId = $redirect->paymentId;

    test()->post('/api/commerce/webhooks/unzer/'.$account->id, ['paymentId' => 's-pay-1'])->assertOk();

    Event::assertDispatched(PaymentAttemptAbandoned::class, fn (PaymentAttemptAbandoned $e): bool => $e->paymentId === $redirect->paymentId
        && $e->provider === SettlementAccount::PROVIDER_UNZER
        && $e->reasonCode === 'canceled');
    Event::assertNotDispatched(PaymentFailed::class);
});

it('settles a superseded Paypage the payer completed after all (D-CHK-02)', function (): void {
    [$account, $order, $fake] = unzerAdapterTestSetup();
    $adapter = app(UnzerSettlementAdapter::class);

    $first = $adapter->startCheckout($account, $order, 'https://brand.test/return');
    $adapter->startCheckout($account, $order, 'https://brand.test/return');

    expect(Payment::withoutBrandScope()->findOrFail($first->paymentId)->status)->toBe(PaymentStatus::Superseded);

    $fake->fetchState = 'completed';
    $fake->fetchOrderId = $first->paymentId;

    test()->post('/api/commerce/webhooks/unzer/'.$account->id, ['paymentId' => 's-pay-1'])->assertOk();

    expect(Payment::withoutBrandScope()->findOrFail($first->paymentId)->status)->toBe(PaymentStatus::Succeeded)
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid);
});
