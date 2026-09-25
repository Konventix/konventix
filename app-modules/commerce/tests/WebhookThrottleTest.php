<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;

/**
 * #71: the PSP webhook routes carry a named rate limiter. Mollie and Unzer
 * answer every request with a provider call (ADR-0039's fetch-back), so a
 * flood of forged notifications is a cost on the organizer's own API quota,
 * not merely noise in the log — and `bootstrap/app.php` applies no `api`
 * throttler at all.
 *
 * The limit is generous on purpose: a real PSP burst (a busy sale settling,
 * a provider replaying a backlog) must never be turned away.
 *
 * #178: the key is provider plus source address, the limit is
 * `commerce.webhooks.rate_limit`, and a refused call answers 429 with
 * `Retry-After`, is logged and is counted as `throttled`.
 */
const WEBHOOK_THROTTLE_TEST_SECRET = 'whsec_throttle_test';

/**
 * A deliberately unsigned POST: the throttle middleware runs before the
 * controller, so an invalid signature is the cheapest way to spend one
 * request against the limiter without touching a provider.
 */
function webhookThrottleTestUnsigned(): TestResponse
{
    return test()->call(
        'POST',
        '/api/commerce/webhooks/stripe',
        server: [
            'HTTP_STRIPE_SIGNATURE' => 't=1,v1=garbage',
            'CONTENT_TYPE' => 'application/json',
        ],
        content: '{}',
    );
}

it('carries the named webhook limiter on all three PSP routes', function (): void {
    $names = ['api.commerce.webhooks.stripe', 'api.commerce.webhooks.mollie', 'api.commerce.webhooks.unzer'];

    foreach ($names as $name) {
        $route = Route::getRoutes()->getByName($name);

        expect($route)->not->toBeNull()
            ->and($route->gatherMiddleware())->toContain('throttle:commerce-webhooks');
    }
});

it('answers the 121st webhook request to one provider in a minute with 429 and Retry-After', function (): void {
    config(['services.stripe.webhook_secret' => WEBHOOK_THROTTLE_TEST_SECRET]);

    // 120 unsigned calls spend the default budget of `stripe|127.0.0.1`;
    // each is refused by the signature check (400), not by the limiter.
    for ($i = 1; $i <= 120; $i++) {
        expect(webhookThrottleTestUnsigned()->getStatusCode())->toBe(400);
    }

    $refused = webhookThrottleTestUnsigned()->assertStatus(429);

    // The limiter decays after one minute, so the wait it names is a whole
    // number of seconds between 1 and 60.
    $retryAfter = $refused->headers->get('Retry-After');

    expect($retryAfter)->toMatch('/^\d+$/')
        ->and((int) $retryAfter)->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(60)
        ->and($refused->headers->get('X-RateLimit-Limit'))->toBe('120');
});

it('keeps a separate budget for each provider', function (): void {
    config(['services.stripe.webhook_secret' => WEBHOOK_THROTTLE_TEST_SECRET]);

    for ($i = 1; $i <= 120; $i++) {
        expect(webhookThrottleTestUnsigned()->getStatusCode())->toBe(400);
    }

    webhookThrottleTestUnsigned()->assertStatus(429);

    // Same address, other provider: `mollie|127.0.0.1` has used 1 of 120.
    // An unknown payment answers 200 so Mollie stops retrying.
    test()->post('/api/commerce/webhooks/mollie/'.(string) Str::ulid())
        ->assertOk()
        ->assertExactJson(['received' => true]);
});

it('keeps a separate budget for each source address', function (): void {
    config(['services.stripe.webhook_secret' => WEBHOOK_THROTTLE_TEST_SECRET, 'commerce.webhooks.rate_limit' => 1]);

    webhookThrottleTestUnsigned()->assertStatus(400);
    webhookThrottleTestUnsigned()->assertStatus(429);

    // `stripe|203.0.113.7` is a fresh key: its first call reaches the handler.
    test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->call(
        'POST',
        '/api/commerce/webhooks/stripe',
        server: ['HTTP_STRIPE_SIGNATURE' => 't=1,v1=garbage', 'CONTENT_TYPE' => 'application/json'],
        content: '{}',
    )->assertStatus(400);
});

it('reads the limit from config', function (): void {
    config(['services.stripe.webhook_secret' => WEBHOOK_THROTTLE_TEST_SECRET, 'commerce.webhooks.rate_limit' => 3]);

    for ($i = 1; $i <= 3; $i++) {
        expect(webhookThrottleTestUnsigned()->getStatusCode())->toBe(400);
    }

    webhookThrottleTestUnsigned()->assertStatus(429);
});

it('counts a throttled webhook once as throttled and logs it', function (): void {
    config(['services.stripe.webhook_secret' => WEBHOOK_THROTTLE_TEST_SECRET, 'commerce.webhooks.rate_limit' => 1]);
    Log::spy();

    // Call 1 reaches the handler (400) and RecordWebhookMetrics counts it
    // as rejected; call 2 is refused by the limiter, which never lets it
    // reach that middleware, so only WebhookThrottle counts it.
    webhookThrottleTestUnsigned()->assertStatus(400);
    webhookThrottleTestUnsigned()->assertStatus(429);

    $rendered = (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());

    expect($rendered)
        ->toContain('konventix_payment_webhooks_total{provider="stripe",outcome="rejected"} 1')
        ->toContain('konventix_payment_webhooks_total{provider="stripe",outcome="throttled"} 1');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'PSP webhook throttled.' && $context['provider'] === 'stripe')
        ->once();
});

it('falls back to 120 when the limit is configured as zero', function (): void {
    config(['services.stripe.webhook_secret' => WEBHOOK_THROTTLE_TEST_SECRET, 'commerce.webhooks.rate_limit' => 0]);

    for ($i = 1; $i <= 120; $i++) {
        expect(webhookThrottleTestUnsigned()->getStatusCode())->toBe(400);
    }

    webhookThrottleTestUnsigned()->assertStatus(429);
});

it('leaves the signed settlement path unthrottled at ordinary volume', function (): void {
    $this->withBrand();
    config(['services.stripe.webhook_secret' => WEBHOOK_THROTTLE_TEST_SECRET]);

    $order = Order::factory()->create([
        'status' => OrderStatus::Pending,
        'total_gross' => '119.00',
        'currency' => 'EUR',
    ]);

    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_STRIPE,
        'external_id' => 'cs_throttle_ok',
        'amount' => '119.00',
        'currency' => 'EUR',
    ]);

    $payload = json_encode([
        'id' => 'evt_throttle_1',
        'object' => 'event',
        'type' => 'checkout.session.completed',
        'data' => ['object' => [
            'object' => 'checkout.session',
            'id' => 'cs_throttle_ok',
            'payment_status' => 'paid',
            'payment_intent' => 'pi_throttle_ok',
        ]],
    ], JSON_THROW_ON_ERROR);

    $timestamp = time();

    test()->call(
        'POST',
        '/api/commerce/webhooks/stripe',
        server: [
            'HTTP_STRIPE_SIGNATURE' => sprintf(
                't=%d,v1=%s',
                $timestamp,
                hash_hmac('sha256', $timestamp.'.'.$payload, WEBHOOK_THROTTLE_TEST_SECRET),
            ),
            'CONTENT_TYPE' => 'application/json',
        ],
        content: $payload,
    )->assertOk();

    expect($payment->refresh()->status)->toBe(PaymentStatus::Succeeded);
});
