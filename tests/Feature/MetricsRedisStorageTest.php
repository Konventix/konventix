<?php

declare(strict_types=1);

use App\Observability\RenderMetrics;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Observability\MetricDefinition;
use Konventix\Platform\Observability\MetricKind;
use Konventix\Platform\Observability\Metrics;
use Prometheus\CollectorRegistry;

/**
 * The rest of the suite runs with `PROMETHEUS_STORAGE=memory` (phpunit.xml),
 * so this is the one place the Redis-backed registry actually renders
 * (ADR-0059, GitLab #173). It proves the fix directly: the dedicated
 * `metrics` Redis connection (config/database.php) carries no phpredis
 * `OPT_PREFIX` even while `database.redis.options.prefix` is set to
 * something else for every other connection — promphp's RedisNg adapter
 * strips a client-side prefix with `ltrim()` (a character mask, not a
 * substring) when it collects, so an `OPT_PREFIX` on that connection makes
 * `/metrics` render garbage or nothing at all. It also overrides
 * `prometheus.redis_prefix` to a test-only value: this test and a running
 * instance (Horizon, scheduler, web) share the same Redis, and the
 * `afterEach` wipe below must never reach the real `konventix:metrics:`
 * prefix a live dashboard reads from.
 */
afterEach(function (): void {
    // Scoped to this test's own prefix (set below), never the real
    // 'konventix:metrics:' one a running instance's Horizon, scheduler and
    // web roles write into — wiping that would zero a live dashboard.
    if (config('prometheus.storage') === 'redis') {
        app(CollectorRegistry::class)->wipeStorage();
    }
});

it('renders through the redis-backed registry on a connection carrying no key prefix', function (): void {
    // A prefix on every other connection, so a passing assertion here
    // cannot be an accident of both connections happening to be unprefixed.
    // A distinct metrics key prefix too, so this test's own wipeStorage()
    // (afterEach above) cannot reach the real 'konventix:metrics:' prefix a
    // live instance sharing this Redis is writing into.
    config([
        'prometheus.storage' => 'redis',
        'prometheus.redis_prefix' => 'konventix:metrics-test:',
        'database.redis.options.prefix' => 'prefix-probe-',
    ]);

    // The provider's CollectorRegistry binding is `scoped`, so rebuild it
    // (and clear the cached instance) to pick up the redis storage just
    // configured above.
    app()->forgetInstance(CollectorRegistry::class);
    app()->forgetScopedInstances();

    expect(Redis::connection('metrics')->client()->getOption(\Redis::OPT_PREFIX))->toBeEmpty()
        ->and(Redis::connection('default')->client()->getOption(\Redis::OPT_PREFIX))->toBe('prefix-probe-');

    $client = Redis::connection('metrics')->client();
    $liveKeysBefore = count($client->keys('konventix:metrics:*'));

    app(MetricCatalog::class)->register(
        new MetricDefinition('redis_storage_probe_total', MetricKind::Counter, 'Proves the redis-backed registry renders (#173).'),
    );

    app(Metrics::class)->increment('redis_storage_probe_total');

    // The write landed under this test's own prefix, and touched nothing
    // under the real one a live instance uses.
    expect($client->keys('konventix:metrics-test:*'))->not->toBeEmpty()
        ->and(count($client->keys('konventix:metrics:*')))->toBe($liveKeysBefore);

    config()->set('health.endpoint_secret', 'metrics-test-secret');

    $this->withHeader('Authorization', 'Bearer metrics-test-secret')
        ->get('/metrics')
        ->assertOk()
        ->assertSee('konventix_redis_storage_probe_total 1', escape: false);
});

it('opens the metrics connection anew when its client died in an outage', function (): void {
    config([
        'prometheus.storage' => 'redis',
        'prometheus.redis_prefix' => 'konventix:metrics-test:',
    ]);
    app()->forgetInstance(CollectorRegistry::class);
    app()->forgetScopedInstances();

    // What a Valkey restart longer than phpredis's retry budget leaves behind
    // in an Octane worker: the connection RedisManager keeps, holding a client
    // that no longer counts itself connected. Before the fix RedisNg refused
    // it on every later request ("Connection to Redis server not established").
    $dead = Redis::connection('metrics')->client();
    $dead->close();
    expect($dead->isConnected())->toBeFalse();

    app(MetricCatalog::class)->register(
        new MetricDefinition('redis_reconnect_probe_total', MetricKind::Counter, 'Proves the metrics registry survives a dead client.'),
    );

    // The next request: Octane has forgotten the scoped registry.
    app()->forgetScopedInstances();
    app(CollectorRegistry::class)
        ->getOrRegisterCounter('konventix', 'redis_reconnect_probe_total', 'Proves the metrics registry survives a dead client.')
        ->inc();

    $fresh = Redis::connection('metrics')->client();

    expect($fresh)->not->toBe($dead)
        ->and($fresh->isConnected())->toBeTrue()
        ->and($fresh->keys('konventix:metrics-test:*'))->not->toBeEmpty();
});

it('keeps a live metrics client rather than reconnecting on every request', function (): void {
    config(['prometheus.storage' => 'redis', 'prometheus.redis_prefix' => 'konventix:metrics-test:']);
    app()->forgetScopedInstances();

    $client = Redis::connection('metrics')->client();
    app(CollectorRegistry::class);
    app()->forgetScopedInstances();
    app(CollectorRegistry::class);

    expect(Redis::connection('metrics')->client())->toBe($client);
});

it('renders a counter whose labels grew after its first write instead of failing the scrape', function (): void {
    config([
        'prometheus.storage' => 'redis',
        'prometheus.redis_prefix' => 'konventix:metrics-test:',
        'health.endpoint_secret' => 'metrics-test-secret',
    ]);
    app()->forgetInstance(CollectorRegistry::class);
    app()->forgetScopedInstances();
    RenderMetrics::forgetReported();

    // An older release wrote the counter with two labels; RedisNg stores those
    // names in the hash's `__meta` once, when the key first joins its index,
    // and never again — what 0.23.5's new `kind` label on
    // community_shoutbox_broadcasts_total ran into on dev.
    app(CollectorRegistry::class)
        ->getOrRegisterCounter('konventix', 'label_drift_probe_total', 'Proves a label change cannot break /metrics.', ['brand', 'outcome'])
        ->inc(['sxlan', 'sent']);

    // The next release: same counter, one label more, written through the catalogue.
    app()->forgetScopedInstances();
    app(MetricCatalog::class)->register(
        new MetricDefinition('label_drift_probe_total', MetricKind::Counter, 'Proves a label change cannot break /metrics.', ['brand', 'kind', 'outcome']),
    );
    app(Metrics::class)->increment('label_drift_probe_total', ['brand' => 'sxlan', 'kind' => 'event', 'outcome' => 'sent']);
    app()->forgetScopedInstances();

    Log::spy();

    $this->withHeader('Authorization', 'Bearer metrics-test-secret')
        ->get('/metrics')
        ->assertOk()
        ->assertSee('konventix_label_drift_probe_total{brand="sxlan",kind="event",outcome="sent"} 1', escape: false)
        ->assertDontSee('array_combine', escape: false)
        ->assertSee('konventix_build_info', escape: false);

    $this->withHeader('Authorization', 'Bearer metrics-test-secret')->get('/metrics')->assertOk();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'metrics.samples_skipped'
            && $context['metric'] === 'konventix_label_drift_probe_total'
            && $context['stored_labels'] === ['brand', 'outcome']
            && $context['skipped'] === 1)
        ->once();
});
