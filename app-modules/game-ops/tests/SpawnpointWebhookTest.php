<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Http\GameOpsWebhookThrottle;
use Konventix\GameOps\Jobs\HandleLeaseChanged;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\WebhookReceipt;
use Konventix\GameOps\Servers\Spawnpoint\SpawnpointWebhookInbox;
use Konventix\Platform\Models\Brand;

/*
 * Spawnpoint's one webhook URL (spec §8.1, guide §6): verified over the
 * raw body against every brand's secret, then the lease's brand label
 * must name the brand whose secret matched, then each event id is
 * processed once. Review Focus 2 and 5.
 */

/** The guide's own fixture: this body, signed with `example-secret`. */
const SPAWNPOINT_WEBHOOK_GUIDE_BODY = '{"id":"evt-4d626fb99c8e25d5","type":"lease.ready","occurredAt":"2026-10-04T18:00:03Z","lease":"lease-d74377905d39a64b","labels":{"konventix.match-id":"4711"}}';

const SPAWNPOINT_WEBHOOK_GUIDE_SIGNATURE = 'sha256=635b6e21cbe98fa77a2d08ca9a5f35f409fdde04a1cf49084e6c6cc429ee0d27';

beforeEach(function (): void {
    Queue::fake([HandleLeaseChanged::class]);
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    $this->connection = spawnpointConnection($this->brand);
    $this->secret = $this->connection->secret('webhook_hmac');
    $this->session = MatchSession::factory()->create(['brand_id' => $this->brand->getKey()]);
    $this->deployment = Deployment::factory()->create([
        'brand_id' => $this->brand->getKey(),
        'match_session_id' => $this->session->getKey(),
        'provider' => DeploymentProvider::Spawnpoint,
        'attempt' => 1,
        'lease_id' => 'lease-d74377905d39a64b',
        'state' => DeploymentState::Allocating,
    ]);
});

/**
 * @param  array<string, string>  $labels
 */
function spawnpointWebhookTestBody(string $type, string $lease, array $labels, string $eventId = 'evt-0000000000000001'): string
{
    return json_encode([
        'id' => $eventId,
        'type' => $type,
        'occurredAt' => '2026-10-04T18:00:03Z',
        'lease' => $lease,
        'labels' => $labels,
    ], JSON_THROW_ON_ERROR);
}

function spawnpointWebhookTestLabels(Brand $brand, MatchSession $session): array
{
    return [
        'konventix.match-id' => $session->competition_match_id,
        'konventix.session-id' => $session->getKey(),
        'konventix.brand-id' => $brand->getKey(),
    ];
}

it('verifies the guide fixture exactly as documented', function (): void {
    $this->connection->forceFill(['secrets' => [...$this->connection->secrets, 'webhook_hmac' => 'example-secret']])->save();

    expect(spawnpointSign(SPAWNPOINT_WEBHOOK_GUIDE_BODY, 'example-secret'))->toBe(SPAWNPOINT_WEBHOOK_GUIDE_SIGNATURE)
        ->and(app(SpawnpointWebhookInbox::class)->brandsFor(SPAWNPOINT_WEBHOOK_GUIDE_BODY, SPAWNPOINT_WEBHOOK_GUIDE_SIGNATURE))
        ->toBe([$this->brand->getKey()]);
});

it('accepts a signed event for a known lease, records it and queues the lease check', function (): void {
    $raw = spawnpointWebhookTestBody('lease.ready', 'lease-d74377905d39a64b', spawnpointWebhookTestLabels($this->brand, $this->session));

    spawnpointPostWebhook($raw, spawnpointSign($raw, $this->secret), 'evt-0000000000000001')->assertOk();

    expect(WebhookReceipt::query()->where('source', 'spawnpoint')->where('event_id', 'evt-0000000000000001')->exists())->toBeTrue();
    Queue::assertPushed(HandleLeaseChanged::class, fn (HandleLeaseChanged $job): bool => $job->deploymentId === $this->deployment->getKey());
});

it('rejects a tampered body, a missing signature and a malformed one with 401', function (): void {
    $raw = spawnpointWebhookTestBody('lease.ready', 'lease-d74377905d39a64b', spawnpointWebhookTestLabels($this->brand, $this->session));
    $signature = spawnpointSign($raw, $this->secret);

    spawnpointPostWebhook(str_replace('lease.ready', 'lease.expired', $raw), $signature)->assertUnauthorized();
    spawnpointPostWebhook($raw, null)->assertUnauthorized();
    spawnpointPostWebhook($raw, 'sha256=XYZ')->assertUnauthorized();
    spawnpointPostWebhook($raw, substr($signature, 7))->assertUnauthorized();

    expect(WebhookReceipt::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('rejects brand A’s signature on a lease labelled for brand B', function (): void {
    $other = Brand::factory()->create();
    $raw = spawnpointWebhookTestBody('lease.ready', 'lease-d74377905d39a64b', [
        ...spawnpointWebhookTestLabels($this->brand, $this->session),
        'konventix.brand-id' => $other->getKey(),
    ]);

    spawnpointPostWebhook($raw, spawnpointSign($raw, $this->secret))->assertUnauthorized();

    Queue::assertNothingPushed();
});

it('never verifies against an empty secret', function (): void {
    $this->connection->forceFill(['secrets' => [...$this->connection->secrets, 'webhook_hmac' => '']])->save();
    $raw = spawnpointWebhookTestBody('lease.ready', 'lease-d74377905d39a64b', spawnpointWebhookTestLabels($this->brand, $this->session));

    spawnpointPostWebhook($raw, spawnpointSign($raw, ''))->assertUnauthorized();
});

it('answers a replayed event id 200 and does nothing the second time', function (): void {
    $raw = spawnpointWebhookTestBody('lease.ready', 'lease-d74377905d39a64b', spawnpointWebhookTestLabels($this->brand, $this->session));
    $signature = spawnpointSign($raw, $this->secret);

    spawnpointPostWebhook($raw, $signature)->assertOk();
    Queue::assertPushed(HandleLeaseChanged::class, 1);
    cache()->flush(); // drop the job's unique lock so only the receipt can stop a second push

    spawnpointPostWebhook($raw, $signature)->assertOk();

    expect(WebhookReceipt::query()->count())->toBe(1);
    Queue::assertPushed(HandleLeaseChanged::class, 1);
});

it('acknowledges build events and leases that are not ours without effect', function (): void {
    $build = json_encode(['id' => 'evt-00000000000000b1', 'type' => 'build.verified', 'occurredAt' => '2026-10-04T12:21:40Z', 'build' => 'cs2-12345678'], JSON_THROW_ON_ERROR);
    $foreign = spawnpointWebhookTestBody('lease.ready', 'lease-ffffffffffffffff', ['some.other-consumer' => 'x'], 'evt-00000000000000f1');
    $unknown = spawnpointWebhookTestBody('lease.ready', 'lease-eeeeeeeeeeeeeeee', [
        ...spawnpointWebhookTestLabels($this->brand, $this->session),
        'konventix.session-id' => '01K6X00000000000000UNKNOWN',
    ], 'evt-00000000000000e1');

    foreach ([$build, $foreign, $unknown] as $raw) {
        spawnpointPostWebhook($raw, spawnpointSign($raw, $this->secret))->assertOk();
    }

    expect(WebhookReceipt::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('defers an event that races the 202 until the lease id is stored (Review Focus 2)', function (): void {
    $session = MatchSession::factory()->create(['brand_id' => $this->brand->getKey(), 'attempt' => 2]);
    $pending = Deployment::factory()->create([
        'brand_id' => $this->brand->getKey(),
        'match_session_id' => $session->getKey(),
        'provider' => DeploymentProvider::Spawnpoint,
        'attempt' => 2,
        'lease_id' => null,
        'state' => DeploymentState::Requested,
    ]);
    $leaseId = 'lease-'.substr(hash('sha256', "konventix-{$session->getKey()}-2"), 0, 16);
    $raw = spawnpointWebhookTestBody('lease.ready', $leaseId, spawnpointWebhookTestLabels($this->brand, $session), 'evt-0000000000000002');

    spawnpointPostWebhook($raw, spawnpointSign($raw, $this->secret))->assertOk();

    Queue::assertPushed(HandleLeaseChanged::class, fn (HandleLeaseChanged $job): bool => $job->deploymentId === $pending->getKey() && $job->delay === 5);
});

it('ignores a racing event whose lease is not this attempt’s', function (): void {
    $session = MatchSession::factory()->create(['brand_id' => $this->brand->getKey(), 'attempt' => 2]);
    Deployment::factory()->create([
        'brand_id' => $this->brand->getKey(),
        'match_session_id' => $session->getKey(),
        'provider' => DeploymentProvider::Spawnpoint,
        'attempt' => 2,
        'lease_id' => null,
        'state' => DeploymentState::Requested,
    ]);
    $attemptOne = 'lease-'.substr(hash('sha256', "konventix-{$session->getKey()}-1"), 0, 16);
    $raw = spawnpointWebhookTestBody('lease.ready', $attemptOne, spawnpointWebhookTestLabels($this->brand, $session), 'evt-0000000000000003');

    spawnpointPostWebhook($raw, spawnpointSign($raw, $this->secret))->assertOk();

    Queue::assertNothingPushed();
});

it('refuses a signed body that is not an event, or whose header id differs', function (): void {
    $garbage = '{"hello":"world"}';
    spawnpointPostWebhook($garbage, spawnpointSign($garbage, $this->secret))->assertBadRequest();

    $raw = spawnpointWebhookTestBody('lease.ready', 'lease-d74377905d39a64b', spawnpointWebhookTestLabels($this->brand, $this->session));
    spawnpointPostWebhook($raw, spawnpointSign($raw, $this->secret), 'evt-ffffffffffffffff')->assertBadRequest();
});

it('throttles at 300 a minute per source and address', function (): void {
    $request = Request::create('/api/game-ops/webhooks/spawnpoint', 'POST', server: ['REMOTE_ADDR' => '10.42.0.7']);
    $request->setRouteResolver(fn () => app('router')->getRoutes()->getByName('api.game-ops.webhooks.spawnpoint'));

    $limit = app(GameOpsWebhookThrottle::class)->limit($request);

    expect($limit->maxAttempts)->toBe(300)
        ->and($limit->key)->toBe('spawnpoint|10.42.0.7');
});

it('looks again in five seconds at a deployment without a lease id yet, and does not ask Spawnpoint', function (): void {
    Http::fake();
    $this->deployment->forceFill(['lease_id' => null, 'state' => DeploymentState::Requested])->save();

    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('attempts')->andReturn(1);
    $queueJob->shouldReceive('release')->once()->with(5);
    $job = new HandleLeaseChanged($this->deployment->getKey());
    $job->setJob($queueJob);

    app()->call([$job, 'handle']);

    Http::assertNothingSent();
    expect($this->deployment->refresh()->state)->toBe(DeploymentState::Requested);
});

it('does not wait for a lease id on a deployment that is no longer requested', function (): void {
    Http::fake();
    $this->deployment->forceFill(['lease_id' => null, 'state' => DeploymentState::Failed])->save();

    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('attempts')->andReturn(1);
    $queueJob->shouldReceive('release')->never();
    $job = new HandleLeaseChanged($this->deployment->getKey());
    $job->setJob($queueJob);

    app()->call([$job, 'handle']);

    Http::assertNothingSent();
});

it('answers 401 to every webhook while no brand has a webhook secret', function (): void {
    $raw = spawnpointWebhookTestBody('lease.ready', 'lease-d74377905d39a64b', spawnpointWebhookTestLabels($this->brand, $this->session));
    $signature = spawnpointSign($raw, $this->secret);
    $this->connection->forceFill(['secrets' => array_diff_key($this->connection->secrets, ['webhook_hmac' => 1])])->save();

    spawnpointPostWebhook($raw, $signature)->assertUnauthorized();
});

it('gives up quietly, without a failed job, once the attempts are used up', function (): void {
    Http::fake();
    $this->deployment->forceFill(['lease_id' => null, 'state' => DeploymentState::Requested])->save();

    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('attempts')->andReturn(3);
    $queueJob->shouldReceive('release')->never();
    $job = new HandleLeaseChanged($this->deployment->getKey());
    $job->setJob($queueJob);

    app()->call([$job, 'handle']);

    Http::assertNothingSent();
});

it('accepts events for either of two brands that share Spawnpoint’s one secret, and refuses a third brand’s label', function (): void {
    $second = Brand::factory()->create();
    $this->activateModule('game-ops', $second);
    spawnpointConnection($second, ['webhook_hmac' => $this->secret]);
    $secondSession = MatchSession::factory()->create(['brand_id' => $second->getKey()]);
    $secondDeployment = Deployment::factory()->create([
        'brand_id' => $second->getKey(),
        'match_session_id' => $secondSession->getKey(),
        'provider' => DeploymentProvider::Spawnpoint,
        'attempt' => 1,
        'lease_id' => 'lease-2222222222222222',
        'state' => DeploymentState::Allocating,
    ]);
    $third = Brand::factory()->create();
    spawnpointConnection($third, ['webhook_hmac' => 'a-different-secret']);

    $first = spawnpointWebhookTestBody('lease.ready', 'lease-d74377905d39a64b', spawnpointWebhookTestLabels($this->brand, $this->session), 'evt-00000000000000a1');
    $other = spawnpointWebhookTestBody('lease.ready', 'lease-2222222222222222', spawnpointWebhookTestLabels($second, $secondSession), 'evt-00000000000000a2');
    $foreign = spawnpointWebhookTestBody('lease.ready', 'lease-d74377905d39a64b', [
        ...spawnpointWebhookTestLabels($this->brand, $this->session),
        'konventix.brand-id' => $third->getKey(),
    ], 'evt-00000000000000a3');

    spawnpointPostWebhook($first, spawnpointSign($first, $this->secret))->assertOk();
    spawnpointPostWebhook($other, spawnpointSign($other, $this->secret))->assertOk();
    spawnpointPostWebhook($foreign, spawnpointSign($foreign, $this->secret))->assertUnauthorized();

    Queue::assertPushed(HandleLeaseChanged::class, 2);
    Queue::assertPushed(HandleLeaseChanged::class, fn (HandleLeaseChanged $job): bool => $job->deploymentId === $secondDeployment->getKey());
    expect(WebhookReceipt::query()->count())->toBe(2);
});

it('skips a connection whose secrets cannot be decrypted instead of failing for every brand', function (): void {
    $broken = Brand::factory()->create();
    $brokenConnection = spawnpointConnection($broken);
    DB::table('game_ops_connections')->where('id', $brokenConnection->getKey())->update(['secrets' => 'not-a-payload']);
    $raw = spawnpointWebhookTestBody('lease.ready', 'lease-d74377905d39a64b', spawnpointWebhookTestLabels($this->brand, $this->session));

    spawnpointPostWebhook($raw, spawnpointSign($raw, $this->secret))->assertOk();

    Queue::assertPushed(HandleLeaseChanged::class, 1);
});
