<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Actions\RecordPaymentFailure;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\PaymentAttemptAbandoned;
use Konventix\Commerce\Events\PaymentFailed;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\Stripe\StripeApi;
use Konventix\Commerce\Settlement\Stripe\StripeCheckoutSession;
use Konventix\Commerce\Settlement\SupersededAttempts;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * D-CHK-02 (#649): one order, one current hosted attempt. Every press of
 * "pay" opens a new PSP session; once it exists, the order's older pending
 * attempts are `superseded` — Stripe's ended at the provider, Mollie's and
 * Unzer's only marked (their adapter tests cover those) — and each raises
 * `PaymentAttemptAbandoned`, never `PaymentFailed`. Order F92AZ4B3 on
 * production had four sessions in nine minutes.
 *
 * Helper names prefixed: Pest helpers are process-global
 * (`.ai/rules/tests.md`).
 */

/**
 * A Stripe that creates sessions and refuses to end any.
 */
final class SupersededAttemptsTestRefusingStripe implements StripeApi
{
    public int $created = 0;

    public function createCheckoutSession(array $params): StripeCheckoutSession
    {
        $this->created++;

        return new StripeCheckoutSession(id: 'cs_refusing_'.$this->created, url: 'https://checkout.stripe.test/refusing');
    }

    public function createRefund(array $params): string
    {
        return 're_unused';
    }

    public function fetchPaymentIntentReversals(string $paymentIntentId): array
    {
        return ['disputes' => [], 'refunds' => []];
    }

    public function fetchCheckoutSession(string $sessionId): array
    {
        return ['status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => null, 'payment_intent_status' => null];
    }

    public function expireCheckoutSession(string $sessionId): void
    {
        throw new RuntimeException('This Checkout Session is not in an expirable state.');
    }
}

/**
 * A buyer with one product in an open cart on a brand that takes Stripe.
 *
 * @return array{0: Cart, 1: SettlementAccount, 2: User}
 */
function supersededAttemptsCart(): array
{
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    $account = cartCheckoutAccount();

    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, fulfillmentVariant(), 1);

    return [$cart->fresh(), $account, $buyer];
}

/** Presses "pay" on the cart — the first time places the order, every later one reuses it. */
function supersededAttemptsPay(Cart $cart, SettlementAccount $account, User $buyer): Payment
{
    $redirect = app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    return Payment::withoutBrandScope()->findOrFail($redirect->paymentId);
}

it('supersedes the earlier attempt once a new session for the same order exists, and ends it at Stripe', function (): void {
    [$cart, $account, $buyer] = supersededAttemptsCart();

    $first = supersededAttemptsPay($cart, $account, $buyer);

    Event::fake([PaymentAttemptAbandoned::class, PaymentFailed::class]);
    $this->travel(2)->minutes();

    $second = supersededAttemptsPay($cart, $account, $buyer);

    $first->refresh();

    expect($first->order_id)->toBe($second->order_id)
        ->and($first->status)->toBe(PaymentStatus::Superseded)
        ->and($first->failure_reason)->toBe(RecordPaymentFailure::REASON_SUPERSEDED)
        ->and($first->failed_at)->not->toBeNull()
        ->and($second->refresh()->status)->toBe(PaymentStatus::Pending)
        ->and(app(StripeApi::class)->expiredSessions)->toBe([$first->external_id]);

    Event::assertDispatchedTimes(PaymentAttemptAbandoned::class, 1);
    Event::assertDispatched(PaymentAttemptAbandoned::class, fn (PaymentAttemptAbandoned $e): bool => $e->paymentId === $first->id
        && $e->orderId === $first->order_id
        && $e->brandId === $first->brand_id
        && $e->provider === SettlementAccount::PROVIDER_STRIPE
        && $e->reasonCode === 'superseded'
        && $e->payerUserId === $buyer->getKey()
        && $e->amount === (string) $first->amount
        && $e->currency === 'EUR'
        && $e->settlementAccountId === $account->id);
    Event::assertNotDispatched(PaymentFailed::class);
});

it('leaves four sessions in nine minutes as three superseded attempts and one open one, paging nobody (F92AZ4B3)', function (): void {
    [$cart, $account, $buyer] = supersededAttemptsCart();

    $attempts = [];

    foreach ([0, 3, 3, 3] as $minutes) {
        $this->travel($minutes)->minutes();
        $attempts[] = supersededAttemptsPay($cart, $account, $buyer);
    }

    $statuses = array_map(fn (Payment $payment): PaymentStatus => $payment->refresh()->status, $attempts);

    expect($statuses)->toBe([PaymentStatus::Superseded, PaymentStatus::Superseded, PaymentStatus::Superseded, PaymentStatus::Pending])
        ->and(app(StripeApi::class)->expiredSessions)->toHaveCount(3);

    // Stripe answers each ended session with `checkout.session.expired`,
    // which finds a row that is no longer pending: silent.
    Event::fake([PaymentAttemptAbandoned::class, PaymentFailed::class]);
    $system = app(ActionDispatcher::class)->as(Actor::system('commerce:webhook-stripe'));

    foreach (array_slice($attempts, 0, 3) as $superseded) {
        $system->dispatch(RecordPaymentFailure::class, $superseded, 'checkout_expired', expired: true);

        expect($superseded->refresh()->status)->toBe(PaymentStatus::Superseded);
    }

    Event::assertNotDispatched(PaymentAttemptAbandoned::class);
    Event::assertNotDispatched(PaymentFailed::class);

    expect(MessageRecord::withoutBrandScope()
        ->whereIn('template_key', ['commerce.payment-failed', 'commerce.operations-notice'])
        ->count())->toBe(0);
});

it('still settles the order when the payer pays a superseded session after all', function (): void {
    [$cart, $account, $buyer] = supersededAttemptsCart();

    $first = supersededAttemptsPay($cart, $account, $buyer);
    supersededAttemptsPay($cart, $account, $buyer);

    expect($first->refresh()->status)->toBe(PaymentStatus::Superseded);

    app(RecordPaymentSuccess::class)->handle($first);

    expect($first->refresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and(Order::withoutBrandScope()->findOrFail($first->order_id)->status)->toBe(OrderStatus::Paid);
});

it('never supersedes a newer attempt, nor a payment a person settles', function (): void {
    $this->withBrand();
    $order = Order::factory()->create(['status' => OrderStatus::Pending]);

    $transfer = Payment::factory()->create(['order_id' => $order->id, 'provider' => SettlementAccount::PROVIDER_BANK_TRANSFER, 'external_id' => null]);
    $older = Payment::factory()->create(['order_id' => $order->id]);
    $current = Payment::factory()->create(['order_id' => $order->id]);
    $newer = Payment::factory()->create(['order_id' => $order->id]);
    $settled = Payment::factory()->succeeded()->create(['order_id' => $order->id]);

    $superseded = app(SupersededAttempts::class)->supersedeOlderThan($current);

    expect(array_map(fn (Payment $payment): string => $payment->id, $superseded))->toBe([$older->id])
        ->and($older->refresh()->status)->toBe(PaymentStatus::Superseded)
        ->and($transfer->refresh()->status)->toBe(PaymentStatus::Pending)
        ->and($current->refresh()->status)->toBe(PaymentStatus::Pending)
        ->and($newer->refresh()->status)->toBe(PaymentStatus::Pending)
        ->and($settled->refresh()->status)->toBe(PaymentStatus::Succeeded);
});

it('logs and goes on when Stripe refuses to end a superseded session', function (): void {
    [$cart, $account, $buyer] = supersededAttemptsCart();
    $stripe = new SupersededAttemptsTestRefusingStripe;
    app()->instance(StripeApi::class, $stripe);

    $first = supersededAttemptsPay($cart, $account, $buyer);

    Log::spy();

    $second = supersededAttemptsPay($cart, $account, $buyer);

    expect($first->refresh()->status)->toBe(PaymentStatus::Superseded)
        ->and($second->refresh()->status)->toBe(PaymentStatus::Pending)
        ->and($second->external_id)->toBe('cs_refusing_2');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'superseded hosted session could not be ended')
            && $context['payment_id'] === $first->id
            && $context['external_id'] === 'cs_refusing_1')
        ->once();
});
