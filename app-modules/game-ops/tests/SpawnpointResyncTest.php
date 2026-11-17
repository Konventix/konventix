<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\WebhookReceipt;
use Konventix\GameOps\Servers\LeaseKeys;
use Konventix\Platform\Models\Brand;

/*
 * The five-minute resync (spec §6.6, guide §7): list every lease labelled
 * with the brand and reconcile both ways. A Ready lease nobody owns is
 * released; a deployment whose lease is gone or ended is handled as if
 * the webhook had come. Old receipts are pruned.
 */

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    $this->connection = spawnpointConnection($this->brand);
    $this->labels = fn (string $sessionId): array => [
        'konventix.match-id' => '01K6X0000000000000000MATCH',
        'konventix.session-id' => $sessionId,
        'konventix.brand-id' => $this->brand->getKey(),
    ];
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function spawnpointResyncTestDeployment(string $brandId, MatchSessionState $sessionState, DeploymentState $state, ?string $leaseId): Deployment
{
    $session = MatchSession::factory()->create(['brand_id' => $brandId, 'state' => $sessionState]);

    return Deployment::factory()->create([
        'brand_id' => $brandId,
        'match_session_id' => $session->getKey(),
        'provider' => DeploymentProvider::Spawnpoint,
        'attempt' => 1,
        'lease_id' => $leaseId,
        'state' => $state,
    ]);
}

it('releases a Ready lease whose deployment ended, and one that belongs to no deployment', function (): void {
    $ended = spawnpointResyncTestDeployment($this->brand->getKey(), MatchSessionState::Ended, DeploymentState::Released, 'lease-000000000000000a');
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases?*' => Http::response(['items' => [
            spawnpointLeaseJson('lease-000000000000000a', 'Ready', ($this->labels)($ended->match_session_id)),
            spawnpointLeaseJson('lease-000000000000000b', 'Ready', ($this->labels)('01K6X00000000000000UNKNOWN')),
        ]]),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases/*' => Http::response(null, 202),
    ]);

    $this->artisan('game-ops:resync')->assertSuccessful();

    Http::assertSent(fn (Request $sent): bool => $sent->method() === 'DELETE' && str_ends_with($sent->url(), '/v1/leases/lease-000000000000000a'));
    Http::assertSent(fn (Request $sent): bool => $sent->method() === 'DELETE' && str_ends_with($sent->url(), '/v1/leases/lease-000000000000000b'));
    expect(spawnpointAssertContract())->toBe(3);
});

it('does not release a lease that already ended in Spawnpoint', function (): void {
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases?*' => Http::response(['items' => [
            spawnpointLeaseJson('lease-000000000000000e', 'Expired', ($this->labels)('01K6X00000000000000UNKNOWN')),
        ]]),
    ]);

    $this->artisan('game-ops:resync')->assertSuccessful();

    Http::assertNotSent(fn (Request $sent): bool => $sent->method() === 'DELETE');
});

it('leaves a lease alone whose deployment is still waiting for its 202', function (): void {
    $pending = spawnpointResyncTestDeployment($this->brand->getKey(), MatchSessionState::Provisioning, DeploymentState::Requested, null);
    $leaseId = LeaseKeys::leaseIdFor(LeaseKeys::idempotencyKeyFor($pending->match_session_id, 1));
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases?*' => Http::response(['items' => [
            spawnpointLeaseJson($leaseId, 'Ready', ($this->labels)($pending->match_session_id)),
        ]]),
    ]);

    $this->artisan('game-ops:resync')->assertSuccessful();

    Http::assertNotSent(fn (Request $sent): bool => $sent->method() === 'DELETE');
    expect($pending->refresh()->state)->toBe(DeploymentState::Requested);
});

it('releases a lease that carries a pending session id but not the derived lease id', function (): void {
    $pending = spawnpointResyncTestDeployment($this->brand->getKey(), MatchSessionState::Provisioning, DeploymentState::Requested, null);
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases?*' => Http::response(['items' => [
            spawnpointLeaseJson('lease-00000000000000ff', 'Ready', ($this->labels)($pending->match_session_id)),
        ]]),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases/*' => Http::response(null, 202),
    ]);

    $this->artisan('game-ops:resync')->assertSuccessful();

    Http::assertSent(fn (Request $sent): bool => $sent->method() === 'DELETE' && str_ends_with($sent->url(), '/v1/leases/lease-00000000000000ff'));
});

it('applies the listed phase to a deployment that missed its webhook', function (): void {
    $deployment = spawnpointResyncTestDeployment($this->brand->getKey(), MatchSessionState::Provisioning, DeploymentState::Allocating, 'lease-000000000000000c');
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases?*' => Http::response(['items' => [
            spawnpointLeaseJson('lease-000000000000000c', 'Failed', ($this->labels)($deployment->match_session_id), ['message' => 'no server within 300s']),
        ]]),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases/*' => Http::response(null, 202),
    ]);
    Queue::fake();

    $this->artisan('game-ops:resync')->assertSuccessful();

    expect($deployment->refresh()->state)->not->toBe(DeploymentState::Allocating);
});

it('treats a lease missing from the list as gone', function (): void {
    $deployment = spawnpointResyncTestDeployment($this->brand->getKey(), MatchSessionState::Live, DeploymentState::InUse, 'lease-000000000000000d');
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases?*' => Http::response(['items' => []]),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases/lease-000000000000000d' => spawnpointProblemResponse(404, 'about:blank', 'Not Found', ['detail' => 'lease lease-000000000000000d not found']),
    ]);
    Queue::fake();

    $this->artisan('game-ops:resync')->assertSuccessful();

    expect($deployment->refresh()->state->holdsServer())->toBeFalse();
});

it('leaves a deployment alone whose lease is missing from the list when the 404 is not Spawnpoint\'s own (C2)', function (): void {
    $deployment = spawnpointResyncTestDeployment($this->brand->getKey(), MatchSessionState::Live, DeploymentState::InUse, 'lease-000000000000000d');
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases?*' => Http::response(['items' => []]),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases/lease-000000000000000d' => Http::response('404 page not found', 404, ['Content-Type' => 'text/plain']),
    ]);
    Queue::fake();

    $this->artisan('game-ops:resync')->assertSuccessful();

    expect($deployment->refresh()->state)->toBe(DeploymentState::InUse)
        ->and($deployment->lease_misses)->toBe(0)
        ->and($deployment->session->refresh()->state)->toBe(MatchSessionState::Live);
});

it('leaves a deployment alone whose lease is missing from the list but still answers', function (): void {
    $deployment = spawnpointResyncTestDeployment($this->brand->getKey(), MatchSessionState::Live, DeploymentState::InUse, 'lease-000000000000000d');
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases?*' => Http::response(['items' => []]),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases/lease-000000000000000d' => Http::response(spawnpointLeaseJson('lease-000000000000000d', 'Ready', ($this->labels)($deployment->match_session_id))),
    ]);
    Queue::fake();

    $this->artisan('game-ops:resync')->assertSuccessful();

    expect($deployment->refresh()->state)->toBe(DeploymentState::InUse)
        ->and($deployment->session->refresh()->state)->toBe(MatchSessionState::Live);
});

it('leaves the holding deployments of a brand alone whose lease list fails', function (): void {
    $deployment = spawnpointResyncTestDeployment($this->brand->getKey(), MatchSessionState::Live, DeploymentState::InUse, 'lease-000000000000000d');
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases?*' => spawnpointProblemResponse(503, 'about:blank', 'Service Unavailable'),
    ]);
    Queue::fake();

    $this->artisan('game-ops:resync')->assertSuccessful();

    expect($deployment->refresh()->state)->toBe(DeploymentState::InUse)
        ->and($deployment->session->refresh()->state)->toBe(MatchSessionState::Live);
    Http::assertNotSent(fn (Request $sent): bool => str_contains($sent->url(), '/v1/leases/'));
});

it('does not release the Ready lease of a deployment in use', function (): void {
    $deployment = spawnpointResyncTestDeployment($this->brand->getKey(), MatchSessionState::Live, DeploymentState::InUse, 'lease-000000000000000d');
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases?*' => Http::response(['items' => [
            spawnpointLeaseJson('lease-000000000000000d', 'Ready', ($this->labels)($deployment->match_session_id)),
        ]]),
    ]);
    Queue::fake();

    $this->artisan('game-ops:resync')->assertSuccessful();

    Http::assertNotSent(fn (Request $sent): bool => $sent->method() === 'DELETE');
    expect($deployment->refresh()->state)->toBe(DeploymentState::InUse);
});

it('never releases a lease labelled for another brand', function (): void {
    $other = Brand::factory()->create();
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases?*' => Http::response(['items' => [
            spawnpointLeaseJson('lease-0000000000000f01', 'Ready', ['konventix.brand-id' => $other->getKey(), 'konventix.session-id' => '01K6X00000000000000UNKNOWN']),
            spawnpointLeaseJson('lease-0000000000000f02', 'Ready', ['konventix.session-id' => '01K6X00000000000000UNKNOWN']),
        ]]),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases/*' => Http::response(null, 202),
    ]);

    $this->artisan('game-ops:resync')->assertSuccessful();

    Http::assertNotSent(fn (Request $sent): bool => $sent->method() === 'DELETE');
});

it('skips a brand with the module off and survives one brand failing', function (): void {
    $off = Brand::factory()->create();
    spawnpointConnection($off);
    $failing = Brand::factory()->create();
    $this->activateModule('game-ops', $failing);
    spawnpointConnection($failing);
    $deployment = spawnpointResyncTestDeployment($this->brand->getKey(), MatchSessionState::Live, DeploymentState::InUse, 'lease-000000000000000d');
    Queue::fake();
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases?*' => fn (Request $sent) => str_contains(urldecode($sent->url()), $failing->getKey())
            ? spawnpointProblemResponse(503, 'about:blank', 'Service Unavailable')
            : Http::response(['items' => []]),
        SPAWNPOINT_TEST_BASE_URL.'/v1/leases/lease-000000000000000d' => spawnpointProblemResponse(404, 'about:blank', 'Not Found', ['detail' => 'lease lease-000000000000000d not found']),
    ]);

    $this->artisan('game-ops:resync')->assertSuccessful();

    Http::assertNotSent(fn (Request $sent): bool => str_contains(urldecode($sent->url()), $off->getKey()));
    expect($deployment->refresh()->state->holdsServer())->toBeFalse();
});

it('prunes receipts older than seven days', function (): void {
    Carbon::setTestNow('2026-10-05 18:00:00');
    WebhookReceipt::query()->insert([
        ['id' => (string) str()->ulid(), 'source' => 'spawnpoint', 'event_id' => 'evt-00000000000000a1', 'received_at' => '2026-09-27 18:00:00'],
        ['id' => (string) str()->ulid(), 'source' => 'spawnpoint', 'event_id' => 'evt-00000000000000a2', 'received_at' => '2026-09-29 18:00:00'],
    ]);
    Http::fake([SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(), SPAWNPOINT_TEST_BASE_URL.'/v1/leases?*' => Http::response(['items' => []])]);

    $this->artisan('game-ops:resync')->assertSuccessful();

    expect(WebhookReceipt::query()->pluck('event_id')->all())->toBe(['evt-00000000000000a2']);
});

it('is scheduled every five minutes without overlapping', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains((string) $event->command, 'game-ops:resync'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('*/5 * * * *')
        ->and($events->first()->withoutOverlapping)->toBeTrue();
});
