<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Konventix\GameOps\Servers\LeasePhase;
use Konventix\GameOps\Servers\LeaseRequest;
use Konventix\GameOps\Servers\LeaseUnconfirmed;
use Konventix\GameOps\Servers\ProviderRejected;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\GameOps\Servers\ServerProviderResolver;
use Konventix\GameOps\Servers\Spawnpoint\SpawnpointDriver;

/*
 * `ServerProvider` + `RenewsLeases` over Spawnpoint (guide §4, §5, §7),
 * every exchange validated against the pinned contract.
 */

const SPAWNPOINT_DRIVER_TEST_LEASE = 'lease-d74377905d39a64b';

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->connection = spawnpointConnection($this->brand);
    $this->driver = app(SpawnpointDriver::class);
    $this->labels = [
        'konventix.match-id' => '01K6X0000000000000000MATCH',
        'konventix.session-id' => '01K6X000000000000000SESSION',
        'konventix.brand-id' => $this->brand->getKey(),
    ];
});

/**
 * Authentik, a default template list (the acquire clamp reads it) and the
 * test's own stubs; a test's `/v1/templates` stub overrides the default.
 */
function spawnpointDriverTestFake(array $api): void
{
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => Http::response(['items' => [[
            'name' => 'cs2-competitive', 'game' => 'cs2', 'buildPolicy' => 'manual', 'activeBuild' => 'cs2-12345678',
            'readyServers' => 2, 'defaultTTLSeconds' => 7200, 'maxTTLSeconds' => 21600,
        ]]]),
        ...$api,
    ]);
}

it('is what the resolver answers for a Spawnpoint connection', function (): void {
    expect(app(ServerProviderResolver::class)->for($this->connection))->toBeInstanceOf(SpawnpointDriver::class);
});

it('acquires with the idempotency key and a deterministic body', function (): void {
    spawnpointDriverTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases' => Http::response(spawnpointLeaseJson(SPAWNPOINT_DRIVER_TEST_LEASE, 'Pending', $this->labels), 202, ['Location' => '/v1/leases/'.SPAWNPOINT_DRIVER_TEST_LEASE])]);

    $request = new LeaseRequest('konventix-01K6X000000000000000SESSION-1', 'cs2-competitive', 7200, $this->labels);
    $lease = $this->driver->acquire($this->connection, $request);

    expect($lease->id)->toBe(SPAWNPOINT_DRIVER_TEST_LEASE)
        ->and($lease->phase)->toBe(LeasePhase::Pending)
        ->and($lease->endpoint)->toBeNull()
        ->and($lease->labels)->toBe($this->labels);

    Http::assertSent(fn (Request $sent): bool => $sent->method() === 'POST'
        && $sent->hasHeader('Idempotency-Key', 'konventix-01K6X000000000000000SESSION-1')
        && $sent->data() === $request->body());
    expect(spawnpointAssertContract())->toBe(2); // the template list (clamp) and the create
});

it('clamps the TTL to the template maximum before it asks', function (): void {
    spawnpointDriverTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases' => Http::response(spawnpointLeaseJson(SPAWNPOINT_DRIVER_TEST_LEASE, 'Pending', $this->labels), 202)]);

    $this->driver->acquire($this->connection, new LeaseRequest('konventix-s-2', 'cs2-competitive', 86400, $this->labels));

    Http::assertSent(fn (Request $sent): bool => $sent->method() === 'POST' && str_ends_with($sent->url(), '/v1/leases') && $sent->data()['ttlSeconds'] === 21600);
    expect(spawnpointAssertContract())->toBe(2);
});

it('leaves the TTL alone when the template list is unreachable or the template unknown', function (): void {
    spawnpointDriverTestFake([
        SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => spawnpointProblemResponse(503, 'about:blank', 'Service Unavailable'),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases' => Http::response(spawnpointLeaseJson(SPAWNPOINT_DRIVER_TEST_LEASE, 'Pending', $this->labels), 202),
    ]);

    $this->driver->acquire($this->connection, new LeaseRequest('konventix-s-3', 'cs2-retakes', 9000, $this->labels));

    Http::assertSent(fn (Request $sent): bool => $sent->method() === 'POST' && str_ends_with($sent->url(), '/v1/leases') && $sent->data()['ttlSeconds'] === 9000);
});

it('returns a replayed lease in whatever phase it is now', function (): void {
    spawnpointDriverTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases' => Http::response(spawnpointLeaseJson(SPAWNPOINT_DRIVER_TEST_LEASE, 'Ready', $this->labels))]);

    $lease = $this->driver->acquire($this->connection, new LeaseRequest('konventix-s-1', 'cs2-competitive', 7200, $this->labels));

    expect($lease->phase)->toBe(LeasePhase::Ready)
        ->and($lease->endpoint?->host)->toBe('10.99.142.111')
        ->and($lease->endpoint?->port)->toBe(27015)
        ->and($lease->endpoint?->tvPort)->toBe(27020)
        ->and($lease->expiresAt?->toIso8601String())->toBe('2026-10-04T20:00:00+00:00')
        ->and(spawnpointAssertContract())->toBe(2);
});

it('reads a lease and answers null once Spawnpoint itself says it is gone', function (): void {
    spawnpointDriverTestFake([
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases/'.SPAWNPOINT_DRIVER_TEST_LEASE => Http::sequence()
            ->push(spawnpointLeaseJson(SPAWNPOINT_DRIVER_TEST_LEASE, 'Allocating', $this->labels))
            ->pushResponse(spawnpointProblemResponse(404, 'about:blank', 'Not Found', ['detail' => 'lease '.SPAWNPOINT_DRIVER_TEST_LEASE.' not found', 'instance' => '/v1/leases/'.SPAWNPOINT_DRIVER_TEST_LEASE])),
    ]);

    expect($this->driver->status($this->connection, SPAWNPOINT_DRIVER_TEST_LEASE)?->phase)->toBe(LeasePhase::Allocating)
        ->and($this->driver->status($this->connection, SPAWNPOINT_DRIVER_TEST_LEASE))->toBeNull()
        ->and(spawnpointAssertContract())->toBe(2);
});

it('takes a dedicated lease-not-found problem for gone as well', function (): void {
    spawnpointDriverTestFake([
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases/'.SPAWNPOINT_DRIVER_TEST_LEASE => spawnpointProblemResponse(404, 'lease-not-found', 'Lease not found'),
    ]);

    expect($this->driver->status($this->connection, SPAWNPOINT_DRIVER_TEST_LEASE))->toBeNull();
});

it('never takes a 404 that is not Spawnpoint\'s own answer for gone (C2)', function (PromiseInterface $answer): void {
    spawnpointDriverTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases/'.SPAWNPOINT_DRIVER_TEST_LEASE => $answer]);

    expect(fn () => $this->driver->status($this->connection, SPAWNPOINT_DRIVER_TEST_LEASE))
        ->toThrow(LeaseUnconfirmed::class);
})->with([
    'an ingress default backend' => fn (): PromiseInterface => Http::response('<html><head><title>404 Not Found</title></head><body>nginx</body></html>', 404, ['Content-Type' => 'text/html']),
    'a plain-text proxy' => fn (): PromiseInterface => Http::response('404 page not found', 404, ['Content-Type' => 'text/plain; charset=utf-8']),
    'a route Spawnpoint does not know' => fn (): PromiseInterface => spawnpointProblemResponse(404, 'about:blank', 'Not Found', ['detail' => 'GET /v1/leases/'.SPAWNPOINT_DRIVER_TEST_LEASE.' is not an operation of this API']),
    'another lease named' => fn (): PromiseInterface => spawnpointProblemResponse(404, 'about:blank', 'Not Found', ['detail' => 'lease lease-0000000000000000 not found']),
    'a bare problem without detail' => fn (): PromiseInterface => spawnpointProblemResponse(404, 'about:blank', 'Not Found'),
]);

it('fetches credentials without exposing them to dumps or serialization', function (): void {
    spawnpointDriverTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases/'.SPAWNPOINT_DRIVER_TEST_LEASE.'/credentials' => Http::response(['rconPassword' => 'c2VjcmV0LXJjb24tcGFzc3dvcmQ', 'serverPassword' => ''], 200, ['Cache-Control' => 'no-store'])]);

    $credentials = $this->driver->credentials($this->connection, SPAWNPOINT_DRIVER_TEST_LEASE);

    expect($credentials->rconPassword())->toBe('c2VjcmV0LXJjb24tcGFzc3dvcmQ')
        ->and($credentials->serverPassword())->toBeNull()
        ->and(print_r($credentials, true))->not->toContain('c2VjcmV0')
        ->and(spawnpointAssertContract())->toBe(1);
});

it('waits when credentials are asked before Ready', function (): void {
    spawnpointDriverTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases/'.SPAWNPOINT_DRIVER_TEST_LEASE.'/credentials' => spawnpointProblemResponse(409, 'lease-not-ready', 'Lease not ready')]);

    expect(fn () => $this->driver->credentials($this->connection, SPAWNPOINT_DRIVER_TEST_LEASE))->toThrow(ProviderUnavailable::class);
});

it('releases on 202, 204 and 404 alike', function (int $status): void {
    spawnpointDriverTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases/'.SPAWNPOINT_DRIVER_TEST_LEASE => $status === 404
        ? spawnpointProblemResponse(404, 'about:blank', 'Not Found')
        : Http::response(null, $status)]);

    $this->driver->release($this->connection, SPAWNPOINT_DRIVER_TEST_LEASE);

    Http::assertSent(fn (Request $sent): bool => $sent->method() === 'DELETE');
})->with([202, 204, 404]);

it('renews to a new total TTL', function (): void {
    spawnpointDriverTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases/'.SPAWNPOINT_DRIVER_TEST_LEASE.'/renew' => Http::response(spawnpointLeaseJson(SPAWNPOINT_DRIVER_TEST_LEASE, 'Ready', $this->labels, ['ttlSeconds' => 10800]))]);

    $lease = $this->driver->renew($this->connection, SPAWNPOINT_DRIVER_TEST_LEASE, 10800);

    expect($lease->ttlSeconds)->toBe(10800);
    Http::assertSent(fn (Request $sent): bool => $sent->data() === ['ttlSeconds' => 10800]);
    expect(spawnpointAssertContract())->toBe(1);
});

it('refuses to renew a finished lease', function (): void {
    spawnpointDriverTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases/'.SPAWNPOINT_DRIVER_TEST_LEASE.'/renew' => spawnpointProblemResponse(409, 'lease-terminal', 'Lease is terminal')]);

    expect(fn () => $this->driver->renew($this->connection, SPAWNPOINT_DRIVER_TEST_LEASE, 10800))->toThrow(ProviderRejected::class);
});

it('pages through labelled leases and restarts once on an expired continue token', function (): void {
    $first = spawnpointLeaseJson('lease-0000000000000001', 'Ready', $this->labels);
    $second = spawnpointLeaseJson('lease-0000000000000002', 'Expired', $this->labels);

    spawnpointDriverTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases*' => Http::sequence()
        ->push(['items' => [$first], 'continue' => 'eyJ2IjoxfQ'])
        ->pushResponse(spawnpointProblemResponse(410, 'continue-expired', 'Continue token expired'))
        ->push(['items' => [$first], 'continue' => 'eyJ2IjoyfQ'])
        ->push(['items' => [$second]])]);

    $leases = $this->driver->leasesLabelled($this->connection, 'konventix.brand-id', $this->brand->getKey());

    expect(array_map(fn ($lease) => $lease->id, $leases))->toBe(['lease-0000000000000001', 'lease-0000000000000002']);
    Http::assertSent(fn (Request $sent): bool => str_contains(urldecode($sent->url()), 'label=konventix.brand-id='.$this->brand->getKey()));
    expect(spawnpointAssertContract())->toBe(4);
});

it('caches templates for ten minutes per connection and secrets', function (): void {
    spawnpointDriverTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => Http::response(['items' => [[
        'name' => 'cs2-competitive', 'game' => 'cs2', 'buildPolicy' => 'manual', 'activeBuild' => 'cs2-12345678',
        'readyServers' => 2, 'defaultTTLSeconds' => 7200, 'maxTTLSeconds' => 21600,
    ]]])]);

    $templates = $this->driver->templates($this->connection);
    $this->driver->templates($this->connection);

    expect($templates)->toHaveCount(1)
        ->and($templates[0]->name)->toBe('cs2-competitive')
        ->and($templates[0]->maxTtlSeconds)->toBe(21600)
        ->and(Cache::has(SpawnpointDriver::templatesCacheKey($this->connection)))->toBeTrue();
    Http::assertSentCount(2); // one token, one templates call
    expect(spawnpointAssertContract())->toBe(1);
});

it('refuses a lease id that is not a Spawnpoint lease id before calling anyone', function (): void {
    Http::fake();

    expect(fn () => $this->driver->status($this->connection, '../templates'))->toThrow(ProviderRejected::class);
    Http::assertNothingSent();
});

it('acquires with the unclamped TTL when the template list is refused or missing', function (int $status): void {
    spawnpointDriverTestFake([
        SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => spawnpointProblemResponse($status, 'about:blank', 'Refused'),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases' => Http::response(spawnpointLeaseJson(SPAWNPOINT_DRIVER_TEST_LEASE, 'Pending', $this->labels), 202),
    ]);

    $lease = $this->driver->acquire($this->connection, new LeaseRequest('konventix-s-4', 'cs2-competitive', 86400, $this->labels));

    expect($lease->id)->toBe(SPAWNPOINT_DRIVER_TEST_LEASE);
    Http::assertSent(fn (Request $sent): bool => $sent->method() === 'POST' && str_ends_with($sent->url(), '/v1/leases') && $sent->data()['ttlSeconds'] === 86400);
})->with([403, 404]);

it('stops listing leases when the server repeats its continue token forever', function (): void {
    $item = spawnpointLeaseJson('lease-0000000000000001', 'Ready', $this->labels);
    spawnpointDriverTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases*' => Http::response(['items' => [$item], 'continue' => 'eyJ2IjoxfQ'])]);

    expect(fn () => $this->driver->leasesLabelled($this->connection, 'konventix.brand-id', $this->brand->getKey()))->toThrow(ProviderUnavailable::class, 'did not end');
    Http::assertSentCount(51); // one token, fifty pages
});

it('refuses a lease whose timestamp is not a date without echoing the body', function (): void {
    spawnpointDriverTestFake([SPAWNPOINT_TEST_BASE_URL.'/v1/leases/'.SPAWNPOINT_DRIVER_TEST_LEASE => Http::response(spawnpointLeaseJson(SPAWNPOINT_DRIVER_TEST_LEASE, 'Ready', $this->labels, ['expiresAt' => 'soon-ish-secret']))]);

    try {
        $this->driver->status($this->connection, SPAWNPOINT_DRIVER_TEST_LEASE);
        $this->fail('A malformed timestamp must not pass.');
    } catch (ProviderRejected $exception) {
        expect($exception->getMessage())->not->toContain('soon-ish-secret');
    }
});
