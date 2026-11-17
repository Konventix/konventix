<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\DeploymentDestroyed;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\GameOps\Events\MatchSessionResultReported;
use Konventix\GameOps\Http\GameOpsWebhookThrottle;
use Konventix\GameOps\Jobs\HandleLeaseChanged;
use Konventix\GameOps\Metrics\GameOpsMetrics;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Models\Brand;

beforeEach(function (): void {
    // The webhook stamp and the silence seed live on the persistent store
    // (0.24.0 spec §3); a store of its own here, so one written to the
    // default cache instead shows up as a failure.
    config(['cache.stores.persistent-probe' => ['driver' => 'array'], 'cache.persistent_store' => 'persistent-probe']);
});

/**
 * ADR-0059 for GameOps (spec §12). Counters from this module's own events,
 * the webhook middleware and Laravel's Http client events; gauges at
 * scrape time with a zero row for every brand.
 *
 * Helper names prefixed: Pest helpers are process-global (.ai/rules/tests.md).
 * `gameOpsMetricsRendered()` lives in Helpers.php: the driver tests use it too.
 */
function gameOpsMetricsScrape(object $test): string
{
    refreshGaugeSnapshots();

    config()->set('health.endpoint_secret', 'game-ops-metrics-secret');

    return $test->withHeader('Authorization', 'Bearer game-ops-metrics-secret')
        ->get('/metrics')
        ->assertOk()
        ->getContent();
}

it('counts servers and failures from GameOps\' own events', function (): void {
    $brand = $this->withBrand();
    $slug = BrandSlugs::of($brand->getKey());
    $id = fn (): string => (string) Str::ulid();
    $at = now()->toIso8601String();

    event(new MatchSessionLive($id(), $id(), (string) $brand->getKey(), $id(), '10.0.0.1', 27015, 27020, null, $at));
    event(new MatchSessionFailed($id(), $id(), (string) $brand->getKey(), 'provisioning_failed', $at));
    event(new MatchSessionFailed($id(), $id(), (string) $brand->getKey(), 'lease_expired', $at));
    event(new MatchSessionFailed($id(), $id(), (string) $brand->getKey(), 'missing_game_accounts', $at));
    event(new MatchSessionFailed($id(), $id(), (string) $brand->getKey(), 'server_lost', $at));
    event(new MatchSessionResultReported($id(), $id(), (string) $brand->getKey(), [], null, [], $at));
    event(new DeploymentDestroyed($id(), $id(), (string) $brand->getKey(), $at));

    expect(gameOpsMetricsRendered())
        ->toContain('konventix_game_ops_leases_total{brand="'.$slug.'",outcome="live"} 1')
        ->toContain('konventix_game_ops_leases_total{brand="'.$slug.'",outcome="failed"} 1')
        ->toContain('konventix_game_ops_leases_total{brand="'.$slug.'",outcome="expired"} 1')
        ->toContain('konventix_game_ops_leases_total{brand="'.$slug.'",outcome="destroyed"} 1')
        ->toContain('konventix_game_ops_leases_total{brand="'.$slug.'",outcome="lost"} 1')
        ->toContain('konventix_game_ops_sessions_failed_total{brand="'.$slug.'",reason="server_lost"} 1')
        ->toContain('konventix_game_ops_sessions_failed_total{brand="'.$slug.'",reason="provisioning_failed"} 1')
        ->toContain('konventix_game_ops_sessions_failed_total{brand="'.$slug.'",reason="missing_game_accounts"} 1')
        ->toContain('konventix_game_ops_results_reported_total{brand="'.$slug.'"} 1');
});

it('counts provider calls only for requests a GameOps driver marked', function (): void {
    Http::fake([
        'spawnpoint.test/*' => Http::sequence()->push(['items' => []], 200)->push(['type' => 'x'], 503),
        'unrelated.test/*' => Http::response('', 500),
    ]);

    Http::withAttributes([GameOpsMetrics::PROVIDER_ATTRIBUTE => 'spawnpoint'])->get('http://spawnpoint.test/v1/templates');
    Http::withAttributes([GameOpsMetrics::PROVIDER_ATTRIBUTE => 'spawnpoint'])->get('http://spawnpoint.test/v1/templates');
    Http::get('http://unrelated.test/x');

    expect(gameOpsMetricsRendered())
        ->toContain('konventix_game_ops_provider_calls_total{provider="spawnpoint",outcome="ok"} 1')
        ->toContain('konventix_game_ops_provider_calls_total{provider="spawnpoint",outcome="server_error"} 1')
        ->not->toContain('unrelated');
});

it('counts webhooks by source and outcome and stamps accepted Spawnpoint deliveries', function (): void {
    $this->withBrand();
    Cache::store('persistent-probe')->forget(GameOpsMetrics::SPAWNPOINT_WEBHOOK_RECEIVED_KEY);

    // No signature: the receiver answers 401 (Task 19), which is `rejected`.
    $this->postJson('/api/game-ops/webhooks/spawnpoint', ['id' => 'evt-0000000000000000'])->assertUnauthorized();
    // An unknown session: 404, which is `invalid`.
    $this->postJson('/api/game-ops/webhooks/tmt2/'.Str::ulid(), [])->assertNotFound();

    expect(gameOpsMetricsRendered())
        ->toContain('konventix_game_ops_webhooks_total{source="spawnpoint",outcome="rejected"} 1')
        ->toContain('konventix_game_ops_webhooks_total{source="tmt2",outcome="invalid"} 1')
        ->and(Cache::store('persistent-probe')->get(GameOpsMetrics::SPAWNPOINT_WEBHOOK_RECEIVED_KEY))->toBeNull();
});

it('reports sessions by state and unhealthy sessions for every brand, zero included', function (): void {
    $brand = $this->withBrand();
    Brand::factory()->create(['slug' => 'no-gameops']);

    $spawnpoint = MatchSession::factory()->count(2)->create(['state' => MatchSessionState::Live]);
    $spawnpoint->each(fn (MatchSession $session) => Deployment::factory()->inUse()->create(['match_session_id' => $session->id]));
    $manual = MatchSession::factory()->create(['state' => MatchSessionState::Live, 'unhealthy_since' => now()->subMinutes(12)]);
    Deployment::factory()->manual()->create(['match_session_id' => $manual->id]);
    // A catalogue server the desk attached, behind an earlier failed Spawnpoint attempt.
    $static = MatchSession::factory()->create(['state' => MatchSessionState::Live]);
    Deployment::factory()->create(['match_session_id' => $static->id, 'state' => DeploymentState::Failed]);
    Deployment::factory()->manual()->create(['match_session_id' => $static->id, 'static_server_id' => StaticServer::factory()->create()->id]);
    MatchSession::factory()->create(['state' => MatchSessionState::Failed]);
    // Terminal sessions are not reported at all.
    MatchSession::factory()->create(['state' => MatchSessionState::Ended]);

    $slug = BrandSlugs::of($brand->getKey());

    expect(gameOpsMetricsScrape($this))
        ->toContain('konventix_game_ops_sessions{brand="'.$slug.'",state="live",provisioner="spawnpoint"} 2')
        ->toContain('konventix_game_ops_sessions{brand="'.$slug.'",state="live",provisioner="manual"} 1')
        ->toContain('konventix_game_ops_sessions{brand="'.$slug.'",state="live",provisioner="static"} 1')
        ->toContain('konventix_game_ops_sessions{brand="'.$slug.'",state="live",provisioner="none"} 0')
        ->toContain('konventix_game_ops_sessions{brand="'.$slug.'",state="failed",provisioner="none"} 1')
        ->toContain('konventix_game_ops_sessions{brand="'.$slug.'",state="waiting",provisioner="spawnpoint"} 0')
        ->toContain('konventix_game_ops_sessions{brand="no-gameops",state="live",provisioner="spawnpoint"} 0')
        ->toContain('konventix_game_ops_sessions_unhealthy{brand="'.$slug.'"} 1')
        ->not->toContain('state="ended"');
});

it('reports sessions past their time without a server, by state, every brand, leaving out stale waiting ones (C4)', function (): void {
    $brand = $this->withBrand();
    Brand::factory()->create(['slug' => 'no-gameops']);

    MatchSession::factory()->create(['state' => MatchSessionState::Waiting, 'scheduled_at' => now()->subMinutes(20)]);
    MatchSession::factory()->create(['state' => MatchSessionState::Provisioning, 'scheduled_at' => now()->subMinutes(6)]);
    MatchSession::factory()->create(['state' => MatchSessionState::Configuring, 'scheduled_at' => now()->subMinutes(8)]);
    // Inside the grace, not yet due, live, failed: none of them is overdue.
    MatchSession::factory()->create(['state' => MatchSessionState::Configuring, 'scheduled_at' => now()->subMinutes(2)]);
    MatchSession::factory()->create(['state' => MatchSessionState::Waiting, 'scheduled_at' => now()->addMinutes(30)]);
    MatchSession::factory()->create(['state' => MatchSessionState::Live, 'scheduled_at' => now()->subMinutes(30)]);
    MatchSession::factory()->create(['state' => MatchSessionState::Failed, 'scheduled_at' => now()->subMinutes(30)]);
    // Past the lead floor and not announced since: the tick will never lease it.
    MatchSession::factory()->create(['state' => MatchSessionState::Waiting, 'scheduled_at' => now()->subHours(3), 'updated_at' => now()->subHours(3)]);

    $slug = BrandSlugs::of($brand->getKey());

    expect(gameOpsMetricsScrape($this))
        ->toContain('konventix_game_ops_sessions_overdue{brand="'.$slug.'",state="waiting"} 1')
        ->toContain('konventix_game_ops_sessions_overdue{brand="'.$slug.'",state="provisioning"} 1')
        ->toContain('konventix_game_ops_sessions_overdue{brand="'.$slug.'",state="configuring"} 1')
        ->toContain('konventix_game_ops_sessions_overdue{brand="no-gameops",state="waiting"} 0');
});

it('reports the Spawnpoint webhook timestamp only where a webhook secret is configured', function (): void {
    $this->withBrand();

    expect(gameOpsMetricsScrape($this))->not->toContain('konventix_game_ops_webhook_last_received_timestamp_seconds{');

    GameOpsConnection::factory()->create([
        'kind' => ConnectionKind::Spawnpoint,
        'base_url' => 'https://spawnpoint-api-dev.example.org',
        'secrets' => ['token_url' => 'https://idp.example/token/', 'client_id' => 'c', 'username' => 'u', 'password' => 'p', 'webhook_hmac' => 'example-secret'],
    ]);
    Cache::store('persistent-probe')->forever(GameOpsMetrics::SPAWNPOINT_WEBHOOK_RECEIVED_KEY, 1_700_000_000);

    expect(gameOpsMetricsScrape($this))
        ->toContain('konventix_game_ops_webhook_last_received_timestamp_seconds{source="spawnpoint"} 1700000000');
});

it('counts an accepted Spawnpoint webhook and stamps the time the silence alert watches', function (): void {
    Queue::fake([HandleLeaseChanged::class]);
    $brand = $this->withBrand();
    $this->activateModule('game-ops', $brand);
    $connection = spawnpointConnection($brand);
    $session = MatchSession::factory()->create(['brand_id' => $brand->getKey()]);
    Deployment::factory()->create([
        'brand_id' => $brand->getKey(),
        'match_session_id' => $session->getKey(),
        'provider' => DeploymentProvider::Spawnpoint,
        'attempt' => 1,
        'lease_id' => 'lease-d74377905d39a64b',
        'state' => DeploymentState::Allocating,
    ]);
    Cache::store('persistent-probe')->forget(GameOpsMetrics::SPAWNPOINT_WEBHOOK_RECEIVED_KEY);
    $this->freezeTime();

    $raw = json_encode([
        'id' => 'evt-0000000000000001',
        'type' => 'lease.ready',
        'occurredAt' => '2026-10-04T18:00:03Z',
        'lease' => 'lease-d74377905d39a64b',
        'labels' => [
            'konventix.match-id' => $session->competition_match_id,
            'konventix.session-id' => $session->getKey(),
            'konventix.brand-id' => $brand->getKey(),
        ],
    ], JSON_THROW_ON_ERROR);

    spawnpointPostWebhook($raw, spawnpointSign($raw, (string) $connection->secret('webhook_hmac')), 'evt-0000000000000001')->assertOk();

    expect(gameOpsMetricsRendered())
        ->toContain('konventix_game_ops_webhooks_total{source="spawnpoint",outcome="accepted"} 1')
        ->and((int) Cache::store('persistent-probe')->get(GameOpsMetrics::SPAWNPOINT_WEBHOOK_RECEIVED_KEY))->toBe(now()->getTimestamp())
        // Not on the evictable cache, where an LRU pass would fake a silence.
        ->and(Cache::get(GameOpsMetrics::SPAWNPOINT_WEBHOOK_RECEIVED_KEY))->toBeNull();
});

it('counts a refused webhook as throttled, because the metrics sit before the throttle', function (): void {
    $this->withBrand();
    // The limiter's own key: md5(limiter name . "source|address").
    $key = md5(GameOpsWebhookThrottle::LIMITER.'spawnpoint|127.0.0.1');
    RateLimiter::increment($key, 60, GameOpsWebhookThrottle::PER_MINUTE);

    $this->postJson('/api/game-ops/webhooks/spawnpoint', ['id' => 'evt-0000000000000002'])->assertTooManyRequests();

    expect(gameOpsMetricsRendered())
        ->toContain('konventix_game_ops_webhooks_total{source="spawnpoint",outcome="throttled"} 1')
        ->and(Cache::store('persistent-probe')->get(GameOpsMetrics::SPAWNPOINT_WEBHOOK_RECEIVED_KEY))->toBeNull();
});

it('keeps the webhook silence seed while scraped and lets it lapse a day after the gauge stopped reporting', function (): void {
    $this->withBrand();
    GameOpsConnection::factory()->create([
        'kind' => ConnectionKind::Spawnpoint,
        'base_url' => 'https://spawnpoint-api-dev.example.org',
        'secrets' => ['token_url' => 'https://idp.example/token/', 'client_id' => 'c', 'username' => 'u', 'password' => 'p', 'webhook_hmac' => 'example-secret'],
    ]);
    Cache::store('persistent-probe')->forget(GameOpsMetrics::SPAWNPOINT_WEBHOOK_RECEIVED_KEY);
    Cache::store('persistent-probe')->forget(GameOpsMetrics::SPAWNPOINT_WEBHOOK_SEEDED_KEY);
    $this->freezeTime();
    $seededAt = now()->getTimestamp();
    $row = fn (int $at): string => 'konventix_game_ops_webhook_last_received_timestamp_seconds{source="spawnpoint"} '.$at;

    expect(gameOpsMetricsScrape($this))->toContain($row($seededAt));

    // Scraped every few hours, the seed stays the first scrape's time.
    $this->travel(20)->hours();
    expect(gameOpsMetricsScrape($this))->toContain($row($seededAt));
    $this->travel(20)->hours();
    expect(gameOpsMetricsScrape($this))->toContain($row($seededAt));

    // Nobody scrapes a row for two days (the HMAC was gone meanwhile): the seed lapses and the next one starts fresh.
    $this->travel(2)->days();

    expect(gameOpsMetricsScrape($this))->toContain($row(now()->getTimestamp()));
});
