<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;

/*
 * Renewal (spec §6.6) through the real driver: a live lease with less than
 * 30 minutes left is renewed to elapsed + the mode's TTL, capped at the
 * template's maxTTLSeconds, and the request satisfies the contract.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-05 18:00:00');
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    spawnpointConnection($this->brand);
    gameOpsFakeHandler(); // liveness polls the handler; TMT2 arrives in slice 4
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function spawnpointRenewalTestLive(string $brandId, CarbonInterface $allocatedAt): Deployment
{
    $mode = GameMode::factory()->create(['brand_id' => $brandId, 'spawnpoint_template' => 'cs2-competitive', 'ttl_seconds' => 7200]);
    $session = MatchSession::factory()->create([
        'brand_id' => $brandId,
        'game_id' => $mode->game_id,
        'game_mode_id' => $mode->getKey(),
        'state' => MatchSessionState::Live,
        'last_handler_seen_at' => now(),
    ]);

    return Deployment::factory()->create([
        'brand_id' => $brandId,
        'match_session_id' => $session->getKey(),
        'provider' => DeploymentProvider::Spawnpoint,
        'lease_id' => 'lease-00000000000000aa',
        'state' => DeploymentState::InUse,
        'allocated_at' => $allocatedAt,
        'expires_at' => now()->addMinutes(20),
    ]);
}

/**
 * The status read that opens every reconcile copies the lease's own times
 * onto the deployment, so the faked lease carries the deployment's.
 */
function spawnpointRenewalTestFake(Deployment $deployment, int $renewedTtl): void
{
    $labels = ['konventix.brand-id' => $deployment->brand_id];
    $times = [
        'allocatedAt' => $deployment->allocated_at->utc()->format('Y-m-d\TH:i:s\Z'),
        'expiresAt' => $deployment->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
    ];

    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => Http::response(['items' => [[
            'name' => 'cs2-competitive', 'game' => 'cs2', 'buildPolicy' => 'manual',
            'readyServers' => 1, 'defaultTTLSeconds' => 7200, 'maxTTLSeconds' => 21600,
        ]]]),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases/lease-00000000000000aa' => Http::response(spawnpointLeaseJson('lease-00000000000000aa', 'Ready', $labels, $times)),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases/lease-00000000000000aa/renew' => Http::response(spawnpointLeaseJson('lease-00000000000000aa', 'Ready', $labels, ['ttlSeconds' => $renewedTtl] + $times)),
    ]);
}

it('renews a lease about to run out to elapsed time plus the mode TTL', function (): void {
    $deployment = spawnpointRenewalTestLive($this->brand->getKey(), now()->subMinutes(100));
    spawnpointRenewalTestFake($deployment, 13200);

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    Http::assertSent(fn (Request $sent): bool => str_ends_with($sent->url(), '/renew') && $sent->data() === ['ttlSeconds' => 6000 + 7200]);
    expect(spawnpointAssertContract())->toBeGreaterThanOrEqual(2);
});

it('caps the renewal at the template maximum', function (): void {
    $deployment = spawnpointRenewalTestLive($this->brand->getKey(), now()->subHours(5));
    spawnpointRenewalTestFake($deployment, 21600);

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    Http::assertSent(fn (Request $sent): bool => str_ends_with($sent->url(), '/renew') && $sent->data() === ['ttlSeconds' => 21600]);
});
