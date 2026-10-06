<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Konventix\GameOps\Metrics\GameOpsMetrics;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ProviderRejected;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\GameOps\Servers\Spawnpoint\SpawnpointClient;

/*
 * The one door to Spawnpoint (guide §3, §9): bearer token, one refresh on
 * 401, problem types mapped to three exceptions by `type`, never by
 * `title` or `detail`, and no body or secret in any message (Review
 * Focus 4).
 */

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->connection = spawnpointConnection($this->brand);
    $this->client = app(SpawnpointClient::class);
});

function spawnpointClientTestFake(array $api): void
{
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        ...$api,
    ]);
}

it('sends the bearer token and returns a successful answer', function (): void {
    spawnpointClientTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => Http::response(['items' => []])]);

    $response = $this->client->send($this->connection, 'templates', 'GET', '/v1/templates');

    expect($response->json('items'))->toBe([]);
    Http::assertSent(fn (Request $request): bool => $request->url() === SPAWNPOINT_TEST_BASE_URL.'/v1/templates'
        && $request->hasHeader('Authorization', 'Bearer token-1'));
    expect(spawnpointAssertContract())->toBe(1);
});

it('marks its requests as Spawnpoint calls and counts the outcomes', function (): void {
    spawnpointClientTestFake([
        SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => Http::response(['items' => []]),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases' => spawnpointProblemResponse(422, 'validation', 'Request body invalid'),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases/lease-down' => Http::failedConnection('cURL error 7'),
    ]);

    $this->client->send($this->connection, 'templates', 'GET', '/v1/templates');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v1/templates')
        && ($request->attributes()[GameOpsMetrics::PROVIDER_ATTRIBUTE] ?? null) === 'spawnpoint');

    try {
        $this->client->send($this->connection, 'acquire', 'POST', '/v1/leases', json: ['template' => 'x'], headers: ['Idempotency-Key' => 'konventix-x-1']);
    } catch (ProviderRejected) {
    }

    try {
        $this->client->send($this->connection, 'status', 'GET', '/v1/leases/lease-down');
    } catch (ProviderUnavailable) {
    }

    expect(gameOpsMetricsRendered())
        ->toContain('konventix_game_ops_provider_calls_total{provider="spawnpoint",outcome="ok"} 1')
        ->toContain('konventix_game_ops_provider_calls_total{provider="spawnpoint",outcome="client_error"} 1')
        ->toContain('konventix_game_ops_provider_calls_total{provider="spawnpoint",outcome="unreachable"}');
});

it('refreshes the token once on a 401 and retries', function (): void {
    spawnpointClientTestFake([
        SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => Http::sequence()
            ->pushResponse(spawnpointProblemResponse(401, 'about:blank', 'Unauthorized'))
            ->push(['items' => []]),
    ]);

    $this->client->send($this->connection, 'templates', 'GET', '/v1/templates');

    $tokens = Http::recorded(fn (Request $request): bool => $request->url() === SPAWNPOINT_TEST_TOKEN_URL);
    $calls = Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/v1/templates'))->values();

    expect($tokens)->toHaveCount(2)
        ->and($calls)->toHaveCount(2)
        ->and($calls[1][0]->header('Authorization'))->toBe(['Bearer token-2'])
        ->and(spawnpointAssertContract())->toBe(2);
});

it('calls a second 401 a configuration error', function (): void {
    spawnpointClientTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => spawnpointProblemResponse(401, 'about:blank', 'Unauthorized')]);

    expect(fn () => $this->client->send($this->connection, 'templates', 'GET', '/v1/templates'))
        ->toThrow(ProviderMisconfigured::class, 'refused twice');
});

it('maps problem types to the three exceptions by type', function (int $status, string $name, string $exception): void {
    spawnpointClientTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases' => spawnpointProblemResponse($status, $name, 'Some title')]);

    expect(fn () => $this->client->send($this->connection, 'acquire', 'POST', '/v1/leases', json: ['template' => 'cs2-competitive'], headers: ['Idempotency-Key' => 'konventix-x-1']))
        ->toThrow($exception);
})->with([
    'insufficient scope' => [403, 'insufficient-scope', ProviderMisconfigured::class],
    'unknown template' => [422, 'unknown-template', ProviderMisconfigured::class],
    'ttl above the template max' => [422, 'ttl-exceeds-max', ProviderMisconfigured::class],
    'key reused with another body' => [422, 'idempotency-key-mismatch', ProviderRejected::class],
    'reserved label' => [422, 'reserved-label', ProviderRejected::class],
    'schema violation' => [422, 'validation', ProviderRejected::class],
    'missing idempotency key' => [400, 'idempotency-key-missing', ProviderRejected::class],
    'lease still releasing' => [409, 'lease-releasing', ProviderUnavailable::class],
    'kubernetes unreachable' => [503, 'about:blank', ProviderUnavailable::class],
    'server error' => [500, 'about:blank', ProviderUnavailable::class],
]);

it('retries a releasing lease after five seconds and honours Retry-After on 503', function (): void {
    spawnpointClientTestFake([
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases' => spawnpointProblemResponse(409, 'lease-releasing', 'Lease is being released'),
        SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => spawnpointProblemResponse(503, 'about:blank', 'Service Unavailable', headers: ['Retry-After' => '7']),
    ]);

    $caught = function (Closure $call): ProviderUnavailable {
        try {
            $call();
        } catch (ProviderUnavailable $e) {
            return $e;
        }

        $this->fail('Expected ProviderUnavailable.');
    };

    $releasing = $caught(fn () => $this->client->send($this->connection, 'acquire', 'POST', '/v1/leases', json: ['template' => 'cs2-competitive'], headers: ['Idempotency-Key' => 'konventix-x-1']));
    $unavailable = $caught(fn () => $this->client->send($this->connection, 'templates', 'GET', '/v1/templates'));

    expect($releasing->retryAfterSeconds)->toBe(5)
        ->and($unavailable->retryAfterSeconds)->toBe(7);
});

it('returns accepted non-2xx answers instead of throwing', function (): void {
    spawnpointClientTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases/lease-d74377905d39a64b' => spawnpointProblemResponse(404, 'about:blank', 'Not Found')]);

    $response = $this->client->send($this->connection, 'status', 'GET', '/v1/leases/lease-d74377905d39a64b', accept: [404]);

    expect($response->status())->toBe(404);
});

it('never puts a problem detail, invalidParams or a secret into the exception or the log', function (): void {
    Log::spy();
    spawnpointClientTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases' => spawnpointProblemResponse(422, 'validation', 'Request body invalid', [
        'detail' => 'labels.rcon must not be hunter2-rcon',
        'invalidParams' => [['name' => 'labels.rcon', 'reason' => 'value hunter2-rcon is reserved']],
    ])]);

    try {
        $this->client->send($this->connection, 'acquire', 'POST', '/v1/leases', json: ['template' => 'cs2-competitive'], headers: ['Idempotency-Key' => 'konventix-x-1']);
        $this->fail('Expected ProviderRejected.');
    } catch (ProviderRejected $e) {
        expect($e->getMessage())->toBe('Spawnpoint acquire failed: 422 validation (Request body invalid)')
            ->and($e->getPrevious())->toBeNull();
    }

    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
});

it('keeps an echoing 500 body and the transport message out of the exception and the log', function (): void {
    Log::spy();
    spawnpointClientTestFake([
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases' => Http::response('<html>proxy echo: password=app-password-secret rcon=hunter2</html>', 500, ['Content-Type' => 'text/html']),
        SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => Http::failedConnection('cURL error 7 for http://x?password=app-password-secret'),
    ]);

    foreach ([['acquire', 'POST', '/v1/leases'], ['templates', 'GET', '/v1/templates']] as [$operation, $method, $path]) {
        try {
            $this->client->send($this->connection, $operation, $method, $path, json: $method === 'POST' ? ['template' => 'cs2-competitive'] : null, headers: $method === 'POST' ? ['Idempotency-Key' => 'konventix-x-1'] : []);
            $this->fail('Expected ProviderUnavailable.');
        } catch (ProviderUnavailable $e) {
            expect($e->getMessage())->not->toContain('app-password-secret')
                ->not->toContain('hunter2')
                ->and($e->getPrevious())->toBeNull();
        }
    }

    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
});

it('cleans control characters and newlines out of a problem title', function (): void {
    spawnpointClientTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases' => Http::response(json_encode([
        'type' => 'https://spawnpoint.sxcs.de/problems/validation',
        'title' => "Bad\nrequest\r\x07 \u{202E}ok",
        'status' => 422,
    ], JSON_THROW_ON_ERROR), 422, ['Content-Type' => 'application/problem+json'])]);

    expect(fn () => $this->client->send($this->connection, 'acquire', 'POST', '/v1/leases', json: ['template' => 'cs2-competitive'], headers: ['Idempotency-Key' => 'konventix-x-1']))
        ->toThrow(ProviderRejected::class, 'Spawnpoint acquire failed: 422 validation (Bad request ok)');
});

it('treats a problem name that is not a plain slug as about:blank', function (string $name): void {
    spawnpointClientTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases' => Http::response(json_encode([
        'type' => 'https://spawnpoint.sxcs.de/problems/'.$name,
        'title' => 'Injected title',
        'status' => 422,
    ], JSON_THROW_ON_ERROR), 422, ['Content-Type' => 'application/problem+json'])]);

    try {
        $this->client->send($this->connection, 'acquire', 'POST', '/v1/leases', json: ['template' => 'cs2-competitive'], headers: ['Idempotency-Key' => 'konventix-x-1']);
        $this->fail('Expected ProviderRejected.');
    } catch (ProviderRejected $e) {
        expect($e->getMessage())->toBe('Spawnpoint acquire failed: 422 about:blank');
    }
})->with([
    'path traversal' => ['validation/../../x'],
    'upper case' => ['Validation'],
    'newline' => ["validation\nfake: 200"],
    'too long' => [str_repeat('a', 65)],
    'empty' => [''],
    'space' => ['a b'],
]);
