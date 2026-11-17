<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Konventix\GameOps\Actions\AcquireServer;
use Konventix\GameOps\Actions\ApplyLeasePhase;
use Konventix\GameOps\Actions\RecordLeaseRequested;
use Konventix\GameOps\Actions\ReleaseDeployment;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\DeploymentDestroyed;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Jobs\AbortHandlerMatch;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Jobs\HandleLeaseChanged;
use Konventix\GameOps\Jobs\ReleaseLease;
use Konventix\GameOps\Jobs\RequestLease;
use Konventix\GameOps\Matches\HandlerUnavailable;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\Lease;
use Konventix\GameOps\Servers\LeaseApi;
use Konventix\GameOps\Servers\LeasePhase;
use Konventix\GameOps\Servers\LeaseRequest;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ProviderRejected;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\GameOps\Servers\ServerCredentials;
use Konventix\GameOps\Servers\ServerProviderResolver;
use Konventix\GameOps\Servers\ServerProviders;
use Konventix\GameOps\Servers\Testing\FakeServerProvider;
use Konventix\Platform\Authorization\ActionDispatcher;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    ['game' => $this->game, 'mode' => $this->mode] = gameOpsStage();
    $this->provider = gameOpsFakeProvider();
    $this->handler = gameOpsFakeHandler();
    $this->session = MatchSession::factory()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);
    Event::fake([MatchSessionFailed::class, DeploymentDestroyed::class]);
});

function gameOpsFailedLease(string $id, string $message = 'No server within 300 s.'): Lease
{
    return new Lease($id, LeasePhase::Failed, [], 7200, null, null, null, $message);
}

it('requests one lease with the per-attempt key, the mode template and the three labels', function (): void {
    $deployment = gameOpsDispatch(AcquireServer::class, $this->session);

    $request = $this->provider->acquired[0];
    expect($this->provider->acquired)->toHaveCount(1)
        ->and($request->idempotencyKey)->toBe("konventix-{$this->session->id}-1")
        ->and($request->body())->toBe([
            'template' => 'cs2-competitive',
            'ttlSeconds' => 7200,
            'labels' => [
                'konventix.brand-id' => $this->brand->id,
                'konventix.match-id' => $this->session->competition_match_id,
                'konventix.session-id' => $this->session->id,
            ],
        ]);

    $deployment->refresh();
    expect($deployment->state)->toBe(DeploymentState::Allocating)
        ->and($deployment->lease_id)->toBe(FakeServerProvider::leaseIdFor("konventix-{$this->session->id}-1"))
        ->and($this->session->refresh()->state)->toBe(MatchSessionState::Provisioning);
});

it('asks once when the lead tick and the desk both start the server', function (): void {
    $first = gameOpsDispatch(AcquireServer::class, $this->session);
    $second = gameOpsDispatch(AcquireServer::class, $this->session);

    expect($second->id)->toBe($first->id)
        ->and($this->provider->acquired)->toHaveCount(1)
        ->and(Deployment::withoutBrandScope()->count())->toBe(1);
});

it('moves a ready lease into configuring and keeps its endpoint and expiry', function (): void {
    Queue::fake([ConfigureMatch::class]);
    $leaseId = FakeServerProvider::leaseIdFor("konventix-{$this->session->id}-1");
    $allocated = CarbonImmutable::parse('2026-10-05T18:00:00Z');
    $this->provider->nextAcquire(FakeServerProvider::readyLease($leaseId, [], $allocated));

    $deployment = gameOpsDispatch(AcquireServer::class, $this->session)->refresh();

    expect($deployment->state)->toBe(DeploymentState::Ready)
        ->and($deployment->host)->toBe('10.99.142.111')
        ->and($deployment->port)->toBe(27015)
        ->and($deployment->tv_port)->toBe(27020)
        ->and($deployment->expires_at?->equalTo($allocated->addHours(2)))->toBeTrue()
        ->and($this->session->refresh()->state)->toBe(MatchSessionState::Configuring);
    Queue::assertPushed(ConfigureMatch::class, fn (ConfigureMatch $job): bool => $job->sessionId === $this->session->id);
});

it('takes a ready lease that arrives before its lease id was recorded', function (): void {
    Queue::fake([ConfigureMatch::class]);
    $this->session->forceFill(['state' => MatchSessionState::Provisioning])->save();
    $deployment = Deployment::factory()->create(['match_session_id' => $this->session->id, 'lease_id' => null, 'state' => DeploymentState::Requested]);

    gameOpsDispatch(ApplyLeasePhase::class, $deployment, FakeServerProvider::readyLease('lease-0123456789abcdef'));

    $deployment->refresh();
    expect($deployment->lease_id)->toBe('lease-0123456789abcdef')
        ->and($deployment->state)->toBe(DeploymentState::Ready)
        ->and($this->session->refresh()->state)->toBe(MatchSessionState::Configuring);
    Queue::assertPushed(ConfigureMatch::class, fn (ConfigureMatch $job): bool => $job->sessionId === $this->session->id);
});

it('releases a lease that becomes ready after its session was cancelled, and never configures it', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Cancelled])->save();
    $deployment = Deployment::factory()->create(['match_session_id' => $this->session->id, 'state' => DeploymentState::Allocating]);

    gameOpsDispatch(ApplyLeasePhase::class, $deployment, FakeServerProvider::readyLease($deployment->lease_id));

    expect($this->provider->released)->toBe([$deployment->lease_id])
        ->and($deployment->refresh()->state)->toBe(DeploymentState::Released)
        ->and($this->handler->configured)->toBe([])
        ->and($this->session->refresh()->state)->toBe(MatchSessionState::Cancelled);
    Event::assertDispatchedTimes(DeploymentDestroyed::class, 1);
});

it('releases a ready lease that belongs to an older attempt', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Provisioning, 'attempt' => 2])->save();
    $old = Deployment::factory()->create(['match_session_id' => $this->session->id, 'attempt' => 1, 'state' => DeploymentState::Allocating, 'created_at' => now()->subMinute()]);
    Deployment::factory()->create(['match_session_id' => $this->session->id, 'attempt' => 2, 'state' => DeploymentState::Allocating]);

    gameOpsDispatch(ApplyLeasePhase::class, $old, FakeServerProvider::readyLease($old->lease_id));

    expect($this->provider->released)->toBe([$old->lease_id])
        ->and($this->session->refresh()->state)->toBe(MatchSessionState::Provisioning);
});

it('retries a failed allocation twice with a fresh key, then hands the match to the desk', function (): void {
    $first = gameOpsDispatch(AcquireServer::class, $this->session)->refresh();

    gameOpsDispatch(ApplyLeasePhase::class, $first, gameOpsFailedLease($first->lease_id));

    $second = $this->session->refresh()->currentDeployment();
    expect($first->refresh()->state)->toBe(DeploymentState::Failed)
        ->and($second?->attempt)->toBe(2)
        ->and($second?->state)->toBe(DeploymentState::Allocating)
        ->and($this->provider->acquired[1]->idempotencyKey)->toBe("konventix-{$this->session->id}-2")
        ->and($this->provider->released)->toBe([$first->lease_id]);

    gameOpsDispatch(ApplyLeasePhase::class, $second, gameOpsFailedLease((string) $second?->lease_id));
    $third = $this->session->refresh()->currentDeployment();
    expect($third?->attempt)->toBe(3);

    gameOpsDispatch(ApplyLeasePhase::class, $third, gameOpsFailedLease((string) $third?->lease_id, 'Still nothing.'));

    $this->session->refresh();
    expect($this->session->state)->toBe(MatchSessionState::Failed)
        ->and($this->session->failure_reason)->toBe(FailureReason::ProvisioningFailed)
        ->and($this->session->failure_detail)->toBe('Still nothing.')
        ->and($this->session->allocation_failures)->toBe(2)
        ->and($this->session->currentDeployment())->toBeNull()
        ->and($this->provider->acquired)->toHaveCount(3);
    Event::assertDispatched(MatchSessionFailed::class, fn (MatchSessionFailed $e): bool => $e->reason === 'provisioning_failed');
});

it('fails at once when Spawnpoint says the connection is wrong', function (): void {
    $this->provider->failNext(new ProviderMisconfigured('https://spawnpoint.sxcs.de/problems/insufficient-scope: Insufficient scope'));

    gameOpsDispatch(AcquireServer::class, $this->session);

    $this->session->refresh();
    expect($this->session->state)->toBe(MatchSessionState::Failed)
        ->and($this->session->failure_reason)->toBe(FailureReason::ProvisioningFailed)
        ->and($this->session->failure_detail)->toContain('insufficient-scope')
        ->and(Deployment::withoutBrandScope()->count())->toBe(1);
});

it('fails at once when the brand has no Spawnpoint connection', function (): void {
    GameOpsConnection::withoutBrandScope()->where('kind', ConnectionKind::Spawnpoint)->delete();

    gameOpsDispatch(AcquireServer::class, $this->session);

    expect($this->session->refresh()->failure_detail)->toBe('No Spawnpoint connection is configured for this brand.')
        ->and($this->provider->acquired)->toBe([]);
});

it('counts an exhausted lease request as a failed allocation and retries with the next key', function (): void {
    $this->provider->failNext(new ProviderUnavailable('Spawnpoint timed out.'));

    // The sync queue runs the job inline, calls its failed() hook and then
    // rethrows; on a real worker the job is retried three times first.
    expect(fn () => gameOpsDispatch(AcquireServer::class, $this->session))->toThrow(ProviderUnavailable::class);

    $deployments = Deployment::withoutBrandScope()->orderBy('attempt')->get();
    expect($deployments)->toHaveCount(2)
        ->and($deployments[0]->state)->toBe(DeploymentState::Failed)
        ->and($deployments[1]->state)->toBe(DeploymentState::Allocating)
        ->and($this->provider->acquired[1]->idempotencyKey)->toBe("konventix-{$this->session->id}-2");
});

it('returns a deployment once and announces its end once', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Live])->save();
    $deployment = Deployment::factory()->inUse()->create(['match_session_id' => $this->session->id]);

    gameOpsDispatch(ReleaseDeployment::class, $deployment);
    gameOpsDispatch(ReleaseDeployment::class, $deployment);

    expect($this->provider->released)->toBe([$deployment->lease_id])
        ->and($deployment->refresh()->state)->toBe(DeploymentState::Released)
        ->and($deployment->released_at)->not->toBeNull();
    Event::assertDispatchedTimes(DeploymentDestroyed::class, 1);
    Event::assertDispatched(DeploymentDestroyed::class, fn (DeploymentDestroyed $e): bool => $e->deploymentId === $deployment->id
        && $e->competitionMatchId === $this->session->competition_match_id);
});

it('treats a vanished lease as released while releasing and as expired while in use past its expiry', function (): void {
    $releasing = Deployment::factory()->create(['match_session_id' => $this->session->id, 'state' => DeploymentState::Releasing]);
    gameOpsDispatch(ApplyLeasePhase::class, $releasing, null);
    expect($releasing->refresh()->state)->toBe(DeploymentState::Released);

    $this->session->forceFill(['state' => MatchSessionState::Live])->save();
    $inUse = Deployment::factory()->inUse()->create(['match_session_id' => $this->session->id, 'expires_at' => now()->subMinute()]);
    gameOpsDispatch(ApplyLeasePhase::class, $inUse, null);

    expect($inUse->refresh()->state)->toBe(DeploymentState::Expired)
        ->and($this->session->refresh()->failure_reason)->toBe(FailureReason::LeaseExpired);
});

it('never calls a lease that vanished before its stored expiry expired: the server was lost (C2)', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Live])->save();
    $inUse = Deployment::factory()->inUse()->create(['match_session_id' => $this->session->id, 'expires_at' => now()->addHour()]);
    gameOpsDispatch(ApplyLeasePhase::class, $inUse, null);

    expect($inUse->refresh()->state)->toBe(DeploymentState::Failed)
        ->and($this->session->refresh()->failure_reason)->toBe(FailureReason::ServerLost);
});

it('hands a live match to the desk when its lease expires, and stops its TMT2 match', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Live, 'handler_match_id' => 'tmt-7'])->save();
    $deployment = Deployment::factory()->inUse()->create(['match_session_id' => $this->session->id]);
    $expired = new Lease((string) $deployment->lease_id, LeasePhase::Expired, [], 7200, null, now()->subHours(2)->toImmutable(), now()->toImmutable(), null);

    gameOpsDispatch(ApplyLeasePhase::class, $deployment, $expired);

    expect($deployment->refresh()->state)->toBe(DeploymentState::Expired)
        ->and($this->session->refresh()->state)->toBe(MatchSessionState::Failed)
        ->and($this->session->failure_reason)->toBe(FailureReason::LeaseExpired);
    Event::assertDispatched(MatchSessionFailed::class, fn (MatchSessionFailed $e): bool => $e->reason === 'lease_expired');
    Event::assertDispatchedTimes(DeploymentDestroyed::class, 1);
    expect($this->handler->aborted)->toBe(['tmt-7'])
        ->and($this->provider->released)->toBe([$deployment->lease_id]);
});

it('hands a live match to the desk when Spawnpoint loses its server', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Live, 'handler_match_id' => 'tmt-8'])->save();
    $deployment = Deployment::factory()->inUse()->create(['match_session_id' => $this->session->id]);

    gameOpsDispatch(ApplyLeasePhase::class, $deployment, gameOpsFailedLease((string) $deployment->lease_id, 'Node drained.'));

    expect($deployment->refresh()->state)->toBe(DeploymentState::Failed)
        ->and($this->session->refresh()->failure_reason)->toBe(FailureReason::ServerLost)
        ->and($this->session->currentDeployment())->toBeNull()
        ->and($this->handler->aborted)->toBe(['tmt-8'])
        ->and($this->provider->released)->toBe([$deployment->lease_id])
        ->and($this->provider->acquired)->toBe([]);
    Event::assertDispatched(MatchSessionFailed::class, fn (MatchSessionFailed $e): bool => $e->reason === 'server_lost');
    Event::assertDispatchedTimes(DeploymentDestroyed::class, 1);
});

it('returns a lease again that is still held while its deployment is releasing', function (): void {
    $deployment = Deployment::factory()->create(['match_session_id' => $this->session->id, 'state' => DeploymentState::Releasing]);

    gameOpsDispatch(ApplyLeasePhase::class, $deployment, FakeServerProvider::readyLease((string) $deployment->lease_id));

    expect($this->provider->released)->toBe([$deployment->lease_id])
        ->and($deployment->refresh()->state)->toBe(DeploymentState::Released);
});

it('reads the lease when told it changed and applies its phase', function (): void {
    Queue::fake([ConfigureMatch::class]);
    $this->session->forceFill(['state' => MatchSessionState::Provisioning])->save();
    $deployment = Deployment::factory()->create(['match_session_id' => $this->session->id]);
    $this->provider->setStatus((string) $deployment->lease_id, FakeServerProvider::readyLease((string) $deployment->lease_id));

    HandleLeaseChanged::dispatch($deployment->id);

    expect($this->provider->statusCalls)->toBe([$deployment->lease_id])
        ->and($deployment->refresh()->state)->toBe(DeploymentState::Ready)
        ->and($this->session->refresh()->state)->toBe(MatchSessionState::Configuring);
    Queue::assertPushed(ConfigureMatch::class, fn (ConfigureMatch $job): bool => $job->sessionId === $this->session->id);
});

function gameOpsUnavailableAfter(int $seconds): ProviderUnavailable
{
    $exception = new ProviderUnavailable('Spawnpoint is busy.');
    $exception->retryAfterSeconds = $seconds;

    return $exception;
}

/**
 * The fake provider behind a decorator that notes the open transaction level
 * at every call, so a test can prove no call is made under a lock.
 *
 * @param  list<int>  $levels
 */
function gameOpsLevelSpy(FakeServerProvider $inner, array &$levels): LeaseApi
{
    return new class($inner, $levels) implements LeaseApi
    {
        /** @param list<int> $levels */
        public function __construct(private readonly FakeServerProvider $inner, private array &$levels) {}

        public function acquire(GameOpsConnection $connection, LeaseRequest $request): Lease
        {
            $this->levels[] = DB::transactionLevel();

            return $this->inner->acquire($connection, $request);
        }

        public function status(GameOpsConnection $connection, string $leaseId): ?Lease
        {
            $this->levels[] = DB::transactionLevel();

            return $this->inner->status($connection, $leaseId);
        }

        public function credentials(GameOpsConnection $connection, string $leaseId): ServerCredentials
        {
            return $this->inner->credentials($connection, $leaseId);
        }

        public function release(GameOpsConnection $connection, string $leaseId): void
        {
            $this->levels[] = DB::transactionLevel();
            $this->inner->release($connection, $leaseId);
        }

        public function leasesLabelled(GameOpsConnection $connection, string $key, string $value): array
        {
            return $this->inner->leasesLabelled($connection, $key, $value);
        }

        public function templates(GameOpsConnection $connection): array
        {
            return $this->inner->templates($connection);
        }
    };
}

it('starts a failed session on a new attempt, never on the key that already failed', function (): void {
    $first = gameOpsDispatch(AcquireServer::class, $this->session);
    $this->session->forceFill(['state' => MatchSessionState::Failed])->save();
    $first->forceFill(['state' => DeploymentState::Failed])->save();

    $second = gameOpsDispatch(AcquireServer::class, $this->session->refresh());

    expect($second->attempt)->toBe(2)
        ->and($this->session->refresh()->attempt)->toBe(2)
        ->and($this->session->state)->toBe(MatchSessionState::Provisioning)
        ->and($this->provider->acquired[1]->idempotencyKey)->toBe("konventix-{$this->session->id}-2");
});

it('gives a retried request the same key and body, and the lease is requested once', function (): void {
    $this->provider->failNext(new ProviderUnavailable('Spawnpoint timed out.'));
    $deployment = Deployment::factory()->create(['match_session_id' => $this->session->id, 'lease_id' => null, 'state' => DeploymentState::Requested]);
    $this->session->forceFill(['state' => MatchSessionState::Provisioning])->save();

    $job = new RequestLease($deployment->id);
    $arguments = [app(ActionDispatcher::class), app(ServerProviders::class)];

    expect(fn () => $job->handle(...$arguments))->toThrow(ProviderUnavailable::class);
    $job->handle(...$arguments);

    expect($this->provider->acquired)->toHaveCount(2)
        ->and($this->provider->acquired[1]->idempotencyKey)->toBe($this->provider->acquired[0]->idempotencyKey)
        ->and($this->provider->acquired[1]->body())->toBe($this->provider->acquired[0]->body())
        ->and($deployment->refresh()->state)->toBe(DeploymentState::Allocating);
});

it('releases a job for the delay Spawnpoint asked for instead of its own backoff', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Provisioning])->save();
    $requested = Deployment::factory()->create(['match_session_id' => $this->session->id, 'lease_id' => null, 'state' => DeploymentState::Requested]);
    $releasing = Deployment::factory()->create(['match_session_id' => $this->session->id, 'state' => DeploymentState::Releasing]);
    $allocating = Deployment::factory()->create(['match_session_id' => $this->session->id]);
    $dispatcher = app(ActionDispatcher::class);
    $providers = app(ServerProviders::class);

    foreach ([new RequestLease($requested->id), new ReleaseLease($releasing->id), new HandleLeaseChanged($allocating->id)] as $job) {
        $queued = Mockery::mock(QueueJob::class);
        $queued->shouldReceive('release')->once()->with(7);
        $job->setJob($queued);
        $this->provider->failNext(gameOpsUnavailableAfter(7));

        $job->handle($dispatcher, $providers);
    }

    expect($requested->refresh()->state)->toBe(DeploymentState::Requested)
        ->and($releasing->refresh()->state)->toBe(DeploymentState::Releasing);
});

it('lets an unavailable provider without a delay fall back to the job backoff', function (): void {
    $deployment = Deployment::factory()->create(['match_session_id' => $this->session->id, 'lease_id' => null, 'state' => DeploymentState::Requested]);
    $this->provider->failNext(new ProviderUnavailable('Spawnpoint timed out.'));

    $job = new RequestLease($deployment->id);
    $queued = Mockery::mock(QueueJob::class);
    $queued->shouldNotReceive('release');
    $job->setJob($queued);

    expect(fn () => $job->handle(app(ActionDispatcher::class), app(ServerProviders::class)))->toThrow(ProviderUnavailable::class)
        ->and($job->backoff())->toBe([5, 20, 60]);
});

it('keeps a deployment releasing when its lease could not be returned', function (Throwable $failure): void {
    $deployment = Deployment::factory()->create(['match_session_id' => $this->session->id, 'state' => DeploymentState::Releasing]);
    $this->provider->failNext($failure);

    try {
        ReleaseLease::dispatchSync($deployment->id);
    } catch (ProviderUnavailable) {
        // The sync queue rethrows after the job's failed() hook ran.
    }

    expect($this->provider->released)->toBe([$deployment->lease_id])
        ->and($deployment->refresh()->state)->toBe(DeploymentState::Releasing);
    Event::assertNotDispatched(DeploymentDestroyed::class);
})->with([
    'unreachable' => fn () => new ProviderUnavailable('Spawnpoint timed out.'),
    'wrong connection' => fn () => new ProviderMisconfigured('insufficient-scope'),
    'rejected' => fn () => new ProviderRejected('bad request'),
]);

it('keeps a deployment releasing when the brand has no Spawnpoint connection', function (): void {
    GameOpsConnection::withoutBrandScope()->where('kind', ConnectionKind::Spawnpoint)->delete();
    $deployment = Deployment::factory()->create(['match_session_id' => $this->session->id, 'state' => DeploymentState::Releasing]);

    ReleaseLease::dispatchSync($deployment->id);

    expect($this->provider->released)->toBe([])
        ->and($deployment->refresh()->state)->toBe(DeploymentState::Releasing);
});

it('ends a deployment that was being returned when Spawnpoint reports its lease failed, and announces it once', function (): void {
    $deployment = Deployment::factory()->inUse()->create(['match_session_id' => $this->session->id, 'state' => DeploymentState::Releasing]);

    gameOpsDispatch(ApplyLeasePhase::class, $deployment, gameOpsFailedLease((string) $deployment->lease_id, 'Node drained.'));

    expect($deployment->refresh()->state)->toBe(DeploymentState::Released)
        ->and($deployment->failure_detail)->toBeNull();
    Event::assertDispatchedTimes(DeploymentDestroyed::class, 1);
    Event::assertNotDispatched(MatchSessionFailed::class);
});

it('treats a lease released or expired before its server was ready as a failed allocation and retries', function (LeasePhase $phase): void {
    $first = gameOpsDispatch(AcquireServer::class, $this->session)->refresh();
    $gone = new Lease((string) $first->lease_id, $phase, [], 7200, null, null, null, null);

    gameOpsDispatch(ApplyLeasePhase::class, $first, $gone);

    $second = $this->session->refresh()->currentDeployment();
    expect($first->refresh()->state)->toBe(DeploymentState::Failed)
        ->and($first->failure_detail)->toContain('before a server was ready')
        ->and($second?->attempt)->toBe(2)
        ->and($this->session->state)->toBe(MatchSessionState::Provisioning)
        ->and($this->provider->acquired)->toHaveCount(2);
    Event::assertNotDispatched(DeploymentDestroyed::class);
})->with([LeasePhase::Released, LeasePhase::Expired]);

it('hands the match to the desk when every lease is released before its server was ready', function (): void {
    $deployment = gameOpsDispatch(AcquireServer::class, $this->session)->refresh();

    foreach ([1, 2, 3] as $attempt) {
        $deployment = $this->session->refresh()->currentDeployment() ?? $deployment;
        gameOpsDispatch(ApplyLeasePhase::class, $deployment, new Lease((string) $deployment->lease_id, LeasePhase::Expired, [], 7200, null, null, null, null));
    }

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Failed)
        ->and($this->session->failure_reason)->toBe(FailureReason::ProvisioningFailed);
    Event::assertNotDispatched(DeploymentDestroyed::class);
});

it('returns the lease a timed-out request may have created before taking the next key', function (): void {
    $this->provider->failNext(new ProviderUnavailable('Spawnpoint timed out.'));

    expect(fn () => gameOpsDispatch(AcquireServer::class, $this->session))->toThrow(ProviderUnavailable::class);

    $first = Deployment::withoutBrandScope()->where('attempt', 1)->firstOrFail();
    $leaseId = FakeServerProvider::leaseIdFor("konventix-{$this->session->id}-1");
    expect($first->lease_id)->toBe($leaseId)
        ->and($first->state)->toBe(DeploymentState::Failed)
        ->and($this->provider->released)->toBe([$leaseId])
        ->and($this->provider->acquired[1]->idempotencyKey)->toBe("konventix-{$this->session->id}-2");
});

it('waits 30 seconds, then 2 minutes, before asking for the next server', function (): void {
    Queue::fake([RequestLease::class]);

    $deployment = gameOpsDispatch(AcquireServer::class, $this->session)->refresh();

    foreach ([1, 2, 3] as $attempt) {
        $deployment = $this->session->refresh()->currentDeployment() ?? $deployment;
        gameOpsDispatch(ApplyLeasePhase::class, $deployment, gameOpsFailedLease(FakeServerProvider::leaseIdFor("konventix-{$this->session->id}-{$deployment->attempt}")));
    }

    $delays = [];
    Queue::assertPushed(RequestLease::class, function (RequestLease $job) use (&$delays): bool {
        $delays[] = $job->delay;

        return true;
    });

    expect($delays)->toBe([null, 30, 120])
        ->and(config('game-ops.acquire_retry_delays'))->toBe([30, 120])
        ->and($this->session->refresh()->state)->toBe(MatchSessionState::Failed);
});

it('returns a lease that appeared while its deployment was already gone', function (): void {
    $deployment = Deployment::factory()->create(['match_session_id' => $this->session->id, 'lease_id' => null, 'state' => DeploymentState::Released]);
    $lease = FakeServerProvider::pendingLease('lease-0123456789abcdef');

    gameOpsDispatch(RecordLeaseRequested::class, $deployment, $lease);

    expect($deployment->refresh()->lease_id)->toBe('lease-0123456789abcdef')
        ->and($deployment->state)->toBe(DeploymentState::Released)
        ->and($this->provider->released)->toBe(['lease-0123456789abcdef']);
});

it('never calls Spawnpoint inside a transaction', function (): void {
    $levels = [];
    app()->instance(ServerProviderResolver::class, ServerProviderResolver::using(gameOpsLevelSpy($this->provider, $levels)));
    $baseline = DB::transactionLevel();

    // Acquire, a failed allocation with its retry and release, a ready lease
    // for a cancelled session, and a lost live server.
    $first = gameOpsDispatch(AcquireServer::class, $this->session)->refresh();
    gameOpsDispatch(ApplyLeasePhase::class, $first, gameOpsFailedLease($first->lease_id));
    $this->session->refresh()->forceFill(['state' => MatchSessionState::Cancelled])->save();
    $second = $this->session->currentDeployment();
    gameOpsDispatch(ApplyLeasePhase::class, $second, FakeServerProvider::readyLease((string) $second?->lease_id));

    $other = MatchSession::factory()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id, 'state' => MatchSessionState::Live, 'handler_match_id' => 'tmt-9']);
    $live = Deployment::factory()->inUse()->create(['match_session_id' => $other->id]);
    gameOpsDispatch(ApplyLeasePhase::class, $live, gameOpsFailedLease((string) $live->lease_id));

    expect(count($levels))->toBeGreaterThanOrEqual(5)
        ->and(array_unique($levels))->toBe([$baseline]);
});

it('keeps secrets out of every queued payload', function (): void {
    $secrets = ['app-password', 'example-secret', 'tmt2-token', 'fake-rcon-password', 'fake-server-password', 'idp.example.test'];
    $deployment = Deployment::factory()->manual()->create(['match_session_id' => $this->session->id]);

    $jobs = [
        new RequestLease($deployment->id),
        new ReleaseLease($deployment->id),
        new HandleLeaseChanged($deployment->id),
        new AbortHandlerMatch($this->session->id, 'tmt-1'),
    ];

    foreach ($jobs as $job) {
        $payload = serialize($job);

        foreach ([...$secrets, 'manual-rcon-secret'] as $secret) {
            expect($payload)->not->toContain($secret);
        }
    }

    expect(array_map(fn (object $job): array => array_keys(get_object_vars($job)), array_slice($jobs, 0, 3)))->each->toContain('deploymentId');
});

it('stops the match TMT2 ran and lets an unreachable TMT2 retry the job', function (): void {
    AbortHandlerMatch::dispatchSync($this->session->id, 'tmt-3');

    expect($this->handler->aborted)->toBe(['tmt-3']);

    $this->handler->failNext(new HandlerUnavailable('TMT2 timed out.'));

    expect(fn () => AbortHandlerMatch::dispatchSync($this->session->id, 'tmt-4'))->toThrow(HandlerUnavailable::class);
});
