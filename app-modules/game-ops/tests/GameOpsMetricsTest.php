<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\DeploymentDestroyed;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\GameOps\Events\MatchSessionResultReported;
use Konventix\GameOps\Metrics\GameOpsMetrics;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Models\Brand;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;

/**
 * ADR-0059 for GameOps (spec §12). Counters from this module's own events,
 * the webhook middleware and Laravel's Http client events; gauges at
 * scrape time with a zero row for every brand.
 *
 * Helper names prefixed: Pest helpers are process-global (.ai/rules/tests.md).
 */
function gameOpsMetricsRendered(): string
{
    return (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());
}

function gameOpsMetricsScrape(object $test): string
{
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
    Cache::forget(GameOpsMetrics::SPAWNPOINT_WEBHOOK_RECEIVED_KEY);

    // No signature: the receiver answers 401 (Task 19), which is `rejected`.
    $this->postJson('/api/game-ops/webhooks/spawnpoint', ['id' => 'evt-0000000000000000'])->assertUnauthorized();
    // An unknown session: 404, which is `invalid`.
    $this->postJson('/api/game-ops/webhooks/tmt2/'.Str::ulid(), [])->assertNotFound();

    expect(gameOpsMetricsRendered())
        ->toContain('konventix_game_ops_webhooks_total{source="spawnpoint",outcome="rejected"} 1')
        ->toContain('konventix_game_ops_webhooks_total{source="tmt2",outcome="invalid"} 1')
        ->and(Cache::get(GameOpsMetrics::SPAWNPOINT_WEBHOOK_RECEIVED_KEY))->toBeNull();
});

it('reports sessions by state and unhealthy sessions for every brand, zero included', function (): void {
    $brand = $this->withBrand();
    Brand::factory()->create(['slug' => 'no-gameops']);

    MatchSession::factory()->count(2)->create(['state' => MatchSessionState::Live]);
    MatchSession::factory()->create(['state' => MatchSessionState::Live, 'unhealthy_since' => now()->subMinutes(12)]);
    MatchSession::factory()->create(['state' => MatchSessionState::Failed]);
    // Terminal sessions are not reported at all.
    MatchSession::factory()->create(['state' => MatchSessionState::Ended]);

    $slug = BrandSlugs::of($brand->getKey());

    expect(gameOpsMetricsScrape($this))
        ->toContain('konventix_game_ops_sessions{brand="'.$slug.'",state="live"} 3')
        ->toContain('konventix_game_ops_sessions{brand="'.$slug.'",state="failed"} 1')
        ->toContain('konventix_game_ops_sessions{brand="'.$slug.'",state="waiting"} 0')
        ->toContain('konventix_game_ops_sessions{brand="no-gameops",state="live"} 0')
        ->toContain('konventix_game_ops_sessions_unhealthy{brand="'.$slug.'"} 1')
        ->not->toContain('state="ended"');
});

it('reports the Spawnpoint webhook timestamp only where a webhook secret is configured', function (): void {
    $this->withBrand();

    expect(gameOpsMetricsScrape($this))->not->toContain('konventix_game_ops_webhook_last_received_timestamp_seconds{');

    GameOpsConnection::factory()->create([
        'kind' => ConnectionKind::Spawnpoint,
        'base_url' => 'https://spawnpoint-api-dev.example.org',
        'secrets' => ['token_url' => 'https://idp.example/token/', 'client_id' => 'c', 'username' => 'u', 'password' => 'p', 'webhook_hmac' => 'example-secret'],
    ]);
    Cache::forever(GameOpsMetrics::SPAWNPOINT_WEBHOOK_RECEIVED_KEY, 1_700_000_000);

    expect(gameOpsMetricsScrape($this))
        ->toContain('konventix_game_ops_webhook_last_received_timestamp_seconds{source="spawnpoint"} 1700000000');
});
