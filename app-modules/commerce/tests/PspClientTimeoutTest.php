<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Konventix\Commerce\Enums\HostedPaymentState;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Exceptions\RefundOutcomeUnclearException;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\Mollie\MollieApi;
use Konventix\Commerce\Settlement\Mollie\SdkMollieApi;
use Konventix\Commerce\Settlement\Stripe\SdkStripeApi;
use Konventix\Commerce\Settlement\Stripe\StripeApi;
use Konventix\Commerce\Settlement\Stripe\StripeSettlementAdapter;
use Konventix\Commerce\Settlement\Unzer\SdkUnzerApi;
use Konventix\Commerce\Settlement\Unzer\TimeBoundCurlAdapter;
use Konventix\Commerce\Settlement\Unzer\UnzerApi;
use Mollie\Api\Exceptions\MollieException;
use Mollie\Api\Http\Adapter\GuzzleMollieHttpAdapter;
use Mollie\Api\MollieApiClient;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use UnzerSDK\Adapter\HttpAdapterInterface;
use UnzerSDK\Exceptions\UnzerApiException;
use UnzerSDK\Unzer;

/**
 * 0.24.0 (spec §7): Stripe, Mollie and Unzer calls give up after 5 s without
 * a connection and 15 s in total, and retry a failed network attempt at most
 * once — set through each SDK's own configuration surface and read back from
 * the clients the container actually builds.
 *
 * The timeout tests point a client at a local socket that accepts the
 * connection and never answers, with a one-second budget and no retry: the
 * real cURL path of each SDK, without the network.
 */
final class PspClientTimeoutTestStripeHttp implements ClientInterface
{
    /** @var list<array{method: string, url: string, headers: list<string>, maxNetworkRetries: ?int}> */
    public array $requests = [];

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        $this->requests[] = ['method' => $method, 'url' => $absUrl, 'headers' => $headers, 'maxNetworkRetries' => $maxNetworkRetries];

        if (str_contains($absUrl, '/checkout/sessions')) {
            return ['{"id":"cs_test_'.count($this->requests).'","object":"checkout.session","url":"https://checkout.stripe.test/'.count($this->requests).'"}', 200, []];
        }

        return ['{"id":"re_test_'.count($this->requests).'","object":"refund"}', 200, []];
    }
}

/**
 * A listening socket nobody accepts on: the kernel completes the handshake
 * from the backlog, so a client connects and then waits for an answer that
 * never comes — a read timeout, not a refused connection.
 *
 * @return array{0: resource, 1: string}
 */
function pspClientTimeoutTestSilentServer(): array
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

    if ($server === false) {
        throw new RuntimeException("Could not open a local socket: {$errorMessage}");
    }

    return [$server, 'http://'.stream_socket_get_name($server, false)];
}

function pspClientTimeoutTestProperty(object $object, string $property): mixed
{
    return new ReflectionProperty($object, $property)->getValue($object);
}

function pspClientTimeoutTestClient(object $api, string $key): object
{
    return new ReflectionMethod($api, 'client')->invoke($api, $key);
}

beforeEach(function (): void {
    config()->set('services.stripe.secret', 'sk_test_psp_timeouts');
});

afterEach(function (): void {
    // The SDK's HTTP client is a static slot; leave it as the SDK found it.
    ApiRequestor::setHttpClient(null);
});

it('builds the Stripe client with 5 s to connect, 15 s in total and one retry', function (): void {
    $api = app(StripeApi::class);

    expect($api)->toBeInstanceOf(SdkStripeApi::class);

    /** @var StripeClient $client */
    $client = pspClientTimeoutTestProperty($api, 'client');
    $http = ApiRequestor::httpClient();

    expect($client->getMaxNetworkRetries())->toBe(1)
        ->and($http)->toBeInstanceOf(CurlClient::class)
        ->and($http->getConnectTimeout())->toBe(5)
        ->and($http->getTimeout())->toBe(15)
        // One instance per process, so the kept-alive connection survives.
        ->and($http)->toBe(app(CurlClient::class));
});

it('takes the Stripe values from config', function (): void {
    config()->set('commerce.psp_timeouts', ['connect' => 3, 'total' => 9, 'retries' => 0]);

    /** @var StripeClient $client */
    $client = pspClientTimeoutTestProperty(app(StripeApi::class), 'client');

    expect($client->getMaxNetworkRetries())->toBe(0)
        ->and(ApiRequestor::httpClient()->getConnectTimeout())->toBe(3)
        ->and(ApiRequestor::httpClient()->getTimeout())->toBe(9);
});

it('falls back to the defaults for a zero timeout rather than waiting for ever', function (): void {
    config()->set('commerce.psp_timeouts', ['connect' => 0, 'total' => 0, 'retries' => -1]);

    /** @var StripeClient $client */
    $client = pspClientTimeoutTestProperty(app(StripeApi::class), 'client');

    expect($client->getMaxNetworkRetries())->toBe(0)
        ->and(ApiRequestor::httpClient()->getConnectTimeout())->toBe(5)
        ->and(ApiRequestor::httpClient()->getTimeout())->toBe(15);
});

it('sends every Stripe write under an idempotency key, the same one for a repeated refund', function (): void {
    // The SDK invents a key for a v1 write only when the deprecated global
    // retry count is set, never for a per-client one — without ours, a
    // refund retried after a lost answer would be a second refund.
    $api = app(StripeApi::class);
    $http = new PspClientTimeoutTestStripeHttp;
    ApiRequestor::setHttpClient($http);
    $refund = fn (string $sequence): array => [
        'payment_intent' => 'pi_test_1',
        'amount' => 100,
        'metadata' => ['konventix_payment' => 'pay_1', 'konventix_refund_sequence' => $sequence],
    ];

    // An operator's retry after a timeout: nothing was recorded, so the
    // same refund of the same payment, under the same key.
    $api->createRefund($refund('0'));
    $api->createRefund($refund('0'));
    // The next refund of the payment, after one was recorded.
    $api->createRefund($refund('1'));
    // A checkout session: a key per call (the descriptor fallback sends
    // different parameters).
    $api->createCheckoutSession(['mode' => 'payment']);
    $api->createCheckoutSession(['mode' => 'payment']);

    $keys = array_map(
        fn (array $request): ?string => collect($request['headers'])
            ->first(fn (string $header): bool => str_starts_with($header, 'Idempotency-Key: ')),
        $http->requests,
    );

    expect($http->requests)->toHaveCount(5)
        ->and($http->requests[0]['maxNetworkRetries'])->toBe(1)
        ->and($keys)->each->not->toBeNull()
        ->and($keys[0])->toBe($keys[1])
        ->and($keys[0])->toBe('Idempotency-Key: '.SdkStripeApi::refundIdempotencyKey($refund('0')))
        ->and($keys[2])->not->toBe($keys[0])
        ->and($keys[3])->not->toBe($keys[4]);

    // The key does not depend on the order the parameters were written in.
    expect(SdkStripeApi::refundIdempotencyKey(['amount' => 100, 'payment_intent' => 'pi_test_1', 'metadata' => ['konventix_refund_sequence' => '0', 'konventix_payment' => 'pay_1']]))
        ->toBe(SdkStripeApi::refundIdempotencyKey($refund('0')));
});

it('turns a Stripe timeout into an unknown refund outcome for the operator, not a refusal and not a 500', function (): void {
    config()->set('commerce.psp_timeouts', ['connect' => 1, 'total' => 1, 'retries' => 0]);
    [$server, $endpoint] = pspClientTimeoutTestSilentServer();

    // Resolved first, so the binding installs the time-bound HTTP client;
    // then the same SDK client, pointed at the silent socket.
    app(StripeApi::class);
    app()->instance(StripeApi::class, new SdkStripeApi(new StripeClient([
        'api_key' => 'sk_test_psp_timeouts',
        'api_base' => $endpoint,
        'max_network_retries' => 0,
    ])));

    $this->withBrand();
    $account = SettlementAccount::factory()->create(['provider' => SettlementAccount::PROVIDER_STRIPE]);
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '10.00', 'currency' => 'EUR']);
    $payment = Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_STRIPE,
        'settlement_account_id' => $account->id,
        'external_id' => 'cs_test_timeout',
        'provider_transaction_id' => 'pi_test_timeout',
        'amount' => '10.00',
        'currency' => 'EUR',
    ]);

    $adapter = app(StripeSettlementAdapter::class);
    $started = microtime(true);

    expect(fn () => $adapter->refund($account->id, $order, '10.00', 'EUR'))
        // A request that timed out may have arrived: not a refusal (#744).
        ->toThrow(RefundOutcomeUnclearException::class)
        // The expiry sweep reads the same failure as "could not ask" (#231).
        ->and($adapter->hostedPaymentState($payment))->toBe(HostedPaymentState::Unreachable)
        ->and(microtime(true) - $started)->toBeLessThan(5.0);

    fclose($server);
});

it('builds the Mollie client with 5 s to connect, 15 s in total and one retry', function (): void {
    $api = app(MollieApi::class);

    expect($api)->toBeInstanceOf(SdkMollieApi::class);

    /** @var MollieApiClient $client */
    $client = pspClientTimeoutTestClient($api, 'test_abcdefghijklmnopqrstuvwxyz0123');
    $adapter = $client->getHttpClient();

    expect($adapter)->toBeInstanceOf(GuzzleMollieHttpAdapter::class);

    /** @var Client $guzzle */
    $guzzle = pspClientTimeoutTestProperty($adapter, 'httpClient');

    expect($guzzle->getConfig('connect_timeout'))->toBe(5)
        ->and($guzzle->getConfig('timeout'))->toBe(15)
        // What the SDK's own client keeps: the bundled CA file, and an HTTP
        // error status answered as a response rather than thrown.
        ->and($guzzle->getConfig('http_errors'))->toBeFalse()
        ->and($guzzle->getConfig('verify'))->toBeString()
        ->and(pspClientTimeoutTestProperty($client, 'retryStrategy')->maxRetries())->toBe(1);
});

it('throws a Mollie exception on a timeout, which the refund reads as an unknown outcome, not a refusal (#744)', function (): void {
    config()->set('commerce.psp_timeouts', ['connect' => 1, 'total' => 1, 'retries' => 0]);
    [$server, $endpoint] = pspClientTimeoutTestSilentServer();

    /** @var MollieApiClient $client */
    $client = pspClientTimeoutTestClient(app(MollieApi::class), 'test_abcdefghijklmnopqrstuvwxyz0123');
    $client->setApiEndpoint($endpoint);
    $started = microtime(true);

    expect(fn () => $client->payments->get('tr_test_timeout'))->toThrow(MollieException::class)
        ->and(microtime(true) - $started)->toBeLessThan(5.0);

    fclose($server);
});

it('builds the Unzer client with 5 s to connect and 15 s in total', function (): void {
    $api = app(UnzerApi::class);

    expect($api)->toBeInstanceOf(SdkUnzerApi::class);

    /** @var Unzer $client */
    $client = pspClientTimeoutTestClient($api, 's-priv-psptimeouts');
    $adapter = $client->getHttpService()->getAdapter();

    expect($adapter)->toBeInstanceOf(TimeBoundCurlAdapter::class)
        ->and($adapter->connectSeconds)->toBe(5)
        ->and($adapter->totalSeconds)->toBe(15);
});

it('throws the Unzer SDK exception on a timeout, which the refund reads as an unknown outcome, not a refusal (#744)', function (): void {
    [$server, $endpoint] = pspClientTimeoutTestSilentServer();

    $adapter = new TimeBoundCurlAdapter(connectSeconds: 1, totalSeconds: 1);
    $adapter->init($endpoint.'/v1/payments/s-pay-1', null, HttpAdapterInterface::REQUEST_GET);
    $started = microtime(true);

    expect(fn () => $adapter->execute())
        ->toThrow(UnzerApiException::class, 'Timeout: The Payment API seems to be not available at the moment!')
        ->and(microtime(true) - $started)->toBeLessThan(5.0);

    fclose($server);
});
