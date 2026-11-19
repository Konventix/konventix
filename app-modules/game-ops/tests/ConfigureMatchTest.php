<?php

declare(strict_types=1);

use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Konventix\GameOps\Actions\AbandonSession;
use Konventix\GameOps\Actions\ApplyLeasePhase;
use Konventix\GameOps\Actions\AttachManualServer;
use Konventix\GameOps\Actions\ConfigureAnyway;
use Konventix\GameOps\Actions\ReleaseDeployment;
use Konventix\GameOps\Actions\RetrySession;
use Konventix\GameOps\Data\ManualServerInput;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Matches\HandlerRejected;
use Konventix\GameOps\Matches\HandlerUnavailable;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\GameOps\Servers\ServerProviders;
use Konventix\GameOps\Servers\Testing\FakeServerProvider;
use Konventix\GameOps\Sessions\IllegalSessionTransition;
use Konventix\GameOps\Sessions\SessionWebhookToken;
use Konventix\Platform\Authorization\ActionDispatcher;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    ['game' => $this->game, 'mode' => $this->mode] = gameOpsStage();
    $this->provider = gameOpsFakeProvider();
    $this->handler = gameOpsFakeHandler();
    $this->session = MatchSession::factory()->configuring()->create([
        'game_id' => $this->game->id,
        'game_mode_id' => $this->mode->id,
        'best_of' => 3,
    ]);
    $this->deployment = Deployment::factory()->ready()->create(['match_session_id' => $this->session->id]);
    Event::fake([MatchSessionLive::class, MatchSessionFailed::class]);
});

it('creates the TMT2 match with rosters, maps, the server and a per-session webhook token, then goes live', function (): void {
    gameOpsLinkRosters($this->session);

    ConfigureMatch::dispatch($this->session->id);

    $call = $this->handler->configured[0];
    $sides = $this->session->sides;
    expect($this->handler->configured)->toHaveCount(1)
        ->and($call['spec']->sessionId)->toBe($this->session->id)
        ->and($call['spec']->bestOf)->toBe(3)
        ->and($call['spec']->mapPool)->toBe($this->session->map_pool)
        ->and($call['spec']->sides[0]->entrantId)->toBe($sides[0]['entrant_id'])
        ->and($call['spec']->sides[0]->name)->toBe('Team Alpha')
        ->and($call['spec']->sides[0]->steamIds)->toBe(['76561198000000001', '76561198000000002'])
        ->and($call['spec']->sides[1]->steamIds)->toBe(['76561198000000003', '76561198000000004'])
        ->and($call['server']->host)->toBe('10.99.142.111')
        ->and($call['server']->port)->toBe(27015)
        ->and($call['rconPassword'])->toBe('fake-rcon-password')
        ->and($call['webhook']->url)->toBe("http://konventix-web.konventix.svc.cluster.local:8000/api/game-ops/webhooks/tmt2/{$this->session->id}")
        ->and($this->provider->credentialCalls)->toBe([$this->deployment->lease_id]);

    $token = $call['webhook']->headers[SessionWebhookToken::HEADER];
    $this->session->refresh();
    expect($this->session->state)->toBe(MatchSessionState::Live)
        ->and($this->session->handler_match_id)->toBe('tmt-1')
        ->and(SessionWebhookToken::matches($token, $this->session->webhook_token_hash))->toBeTrue()
        ->and($this->session->webhook_token_hash)->not->toBe($token)
        ->and($this->session->live_at)->not->toBeNull()
        ->and($this->deployment->refresh()->state)->toBe(DeploymentState::InUse);

    Event::assertDispatched(MatchSessionLive::class, fn (MatchSessionLive $live): bool => $live->matchSessionId === $this->session->id
        && $live->competitionMatchId === $this->session->competition_match_id
        && $live->deploymentId === $this->deployment->id
        && $live->connectHost === '10.99.142.111'
        && $live->connectPort === 27015
        && $live->tvPort === 27020
        && $live->serverPassword === 'fake-server-password');
});

it('hands a match with unlinked players to the desk, and configures without them only when the desk says so', function (): void {
    $sides = $this->session->sides;
    gameOpsLinkSteam($sides[0]['member_user_ids'][0], '76561198000000001');
    gameOpsLinkSteam($sides[0]['member_user_ids'][1], '76561198000000002');

    ConfigureMatch::dispatch($this->session->id);

    $this->session->refresh();
    expect($this->session->state)->toBe(MatchSessionState::Failed)
        ->and($this->session->failure_reason)->toBe(FailureReason::MissingGameAccounts)
        ->and($this->session->failure_detail)->toBe('2 players have no linked Steam account (side 1: 0, side 2: 2).')
        ->and($this->handler->configured)->toBe([])
        ->and($this->deployment->refresh()->state)->toBe(DeploymentState::Ready);

    gameOpsDispatch(ConfigureAnyway::class, $this->session);

    $this->session->refresh();
    expect($this->session->state)->toBe(MatchSessionState::Live)
        ->and($this->session->allow_missing_accounts)->toBeTrue()
        ->and($this->handler->configured[0]['spec']->sides[1]->steamIds)->toBe([]);
});

it('fails configuring when the brand has no TMT2 connection', function (): void {
    gameOpsLinkRosters($this->session);
    GameOpsConnection::withoutBrandScope()->where('kind', ConnectionKind::Tmt2)->delete();

    ConfigureMatch::dispatch($this->session->id);

    expect($this->session->refresh()->failure_reason)->toBe(FailureReason::ConfigureFailed)
        ->and($this->session->failure_detail)->toBe('No TMT2 connection is configured for this brand.');
});

it('fails configuring when TMT2 refuses the match, and keeps the server for the desk', function (): void {
    gameOpsLinkRosters($this->session);
    $this->handler->failNext(new HandlerRejected('TMT2 answered 400.'));

    ConfigureMatch::dispatch($this->session->id);

    expect($this->session->refresh()->failure_reason)->toBe(FailureReason::ConfigureFailed)
        ->and($this->session->failure_detail)->toBe('TMT2 answered 400.')
        ->and($this->deployment->refresh()->state)->toBe(DeploymentState::Ready)
        ->and($this->provider->released)->toBe([]);
    Event::assertDispatched(MatchSessionFailed::class, fn (MatchSessionFailed $e): bool => $e->reason === 'configure_failed');
});

it('retries an unreachable TMT2 and fails the session when the job gives up', function (): void {
    gameOpsLinkRosters($this->session);
    $this->handler->failNext(new HandlerUnavailable('TMT2 timed out.'));

    expect(fn () => ConfigureMatch::dispatch($this->session->id))->toThrow(HandlerUnavailable::class);

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Failed)
        ->and($this->session->failure_reason)->toBe(FailureReason::ConfigureFailed);
});

it('aborts the new TMT2 match and returns the server when the desk abandons while it is being configured', function (): void {
    gameOpsLinkRosters($this->session);
    $this->handler->onConfigure(fn () => gameOpsDispatch(AbandonSession::class, $this->session));

    ConfigureMatch::dispatch($this->session->id);

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Cancelled)
        ->and($this->handler->aborted)->toBe(['tmt-1'])
        ->and($this->provider->released)->toBe([$this->deployment->lease_id])
        ->and($this->deployment->refresh()->state)->toBe(DeploymentState::Released);
    Event::assertNotDispatched(MatchSessionLive::class);
});

it('switches to a manual server attached while the lease was being configured', function (): void {
    gameOpsLinkRosters($this->session);
    $this->handler->onConfigure(fn () => gameOpsAttachManualMidConfigure($this->session));

    Queue::fake([ConfigureMatch::class]);

    expect(gameOpsConfigureWithFollowUps($this->session->id))->toBe(1);

    $this->session->refresh();
    $manual = $this->session->currentDeployment();
    expect($this->session->state)->toBe(MatchSessionState::Live)
        ->and($this->session->handler_match_id)->toBe('tmt-2')
        ->and($manual?->provider)->toBe(DeploymentProvider::Manual)
        ->and($manual?->state)->toBe(DeploymentState::InUse)
        ->and($this->handler->configured[1]['server']->host)->toBe('192.168.10.20')
        ->and($this->handler->configured[1]['rconPassword'])->toBe('manual-rcon-secret')
        ->and($this->handler->aborted)->toBe(['tmt-1'])
        ->and($this->provider->released)->toBe([$this->deployment->lease_id]);
    Event::assertDispatchedTimes(MatchSessionLive::class, 1);
});

it('keeps a manual server password out of every job payload and wipes it on release', function (): void {
    Queue::fake([ConfigureMatch::class]);

    $manual = gameOpsDispatch(AttachManualServer::class, $this->session, new ManualServerInput('192.168.10.20', 27015, 'manual-rcon-secret', null));

    Queue::assertPushed(ConfigureMatch::class, fn (ConfigureMatch $job): bool => $job->sessionId === $this->session->id
        && ! str_contains(serialize($job), 'manual-rcon-secret'));
    expect((string) DB::table('game_ops_deployments')->where('id', $manual->id)->value('manual_secrets'))->not->toContain('manual-rcon-secret')
        ->and($this->deployment->refresh()->state)->toBe(DeploymentState::Released);

    gameOpsDispatch(ReleaseDeployment::class, $manual);

    expect($manual->refresh()->state)->toBe(DeploymentState::Released)
        ->and(DB::table('game_ops_deployments')->where('id', $manual->id)->value('manual_secrets'))->toBeNull();
});

it('never queues a job that carries the server credentials', function (): void {
    Queue::fake([ConfigureMatch::class]);
    $this->session->forceFill(['state' => MatchSessionState::Provisioning])->save();
    $this->deployment->forceFill(['state' => DeploymentState::Allocating])->save();

    gameOpsDispatch(ApplyLeasePhase::class, $this->deployment, FakeServerProvider::readyLease((string) $this->deployment->lease_id));

    Queue::assertPushed(ConfigureMatch::class, fn (ConfigureMatch $job): bool => ! str_contains(serialize($job), 'fake-rcon-password')
        && ! str_contains(serialize($job), 'fake-server-password'));
});

it('retries a failed session on a fresh server with the next key and returns the old one', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::ConfigureFailed, 'failed_at' => now()])->save();

    $fresh = gameOpsDispatch(RetrySession::class, $this->session);

    expect($this->provider->released)->toBe([$this->deployment->lease_id])
        ->and($fresh->attempt)->toBe(2)
        ->and($this->provider->acquired[0]->idempotencyKey)->toBe("konventix-{$this->session->id}-2")
        ->and($this->session->refresh()->state)->toBe(MatchSessionState::Provisioning)
        ->and($this->session->failure_reason)->toBeNull();
});

it('refuses a manual server, a retry or configure anyway where the session does not allow it', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Live])->save();

    expect(fn () => gameOpsDispatch(AttachManualServer::class, $this->session, new ManualServerInput('192.168.10.20', 27015, 'x', null)))
        ->toThrow(IllegalSessionTransition::class)
        ->and(fn () => gameOpsDispatch(RetrySession::class, $this->session))->toThrow(IllegalSessionTransition::class)
        ->and(fn () => gameOpsDispatch(ConfigureAnyway::class, $this->session))->toThrow(IllegalSessionTransition::class);
});

it('aborts the TMT2 match and returns the server when the desk abandons a live session', function (): void {
    $live = MatchSession::factory()->live()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);
    $inUse = Deployment::factory()->inUse()->create(['match_session_id' => $live->id]);

    gameOpsDispatch(AbandonSession::class, $live);

    expect($live->refresh()->state)->toBe(MatchSessionState::Cancelled)
        ->and($this->handler->aborted)->toBe([$live->handler_match_id])
        ->and($this->provider->released)->toBe([$inUse->lease_id]);
});

it('fails a session whose map pool can no longer carry its best-of before it calls TMT2, and keeps the server', function (): void {
    gameOpsLinkRosters($this->session);
    $this->session->forceFill(['best_of' => 3, 'map_pool' => ['de_ancient', 'de_anubis']])->save();

    ConfigureMatch::dispatch($this->session->id);

    $this->session->refresh();
    expect($this->session->state)->toBe(MatchSessionState::Failed)
        ->and($this->session->failure_reason)->toBe(FailureReason::ConfigureFailed)
        ->and($this->session->failure_detail)->toBe('The map pool has 2 maps, fewer than best of 3 needs.')
        ->and($this->handler->configured)->toBe([])
        ->and($this->provider->credentialCalls)->toBe([])
        ->and($this->provider->released)->toBe([])
        ->and($this->deployment->refresh()->state)->toBe(DeploymentState::Ready);
});

it('configures straight after a lease turns ready, with no hand-off in between', function (): void {
    gameOpsLinkRosters($this->session);
    $this->session->forceFill(['state' => MatchSessionState::Provisioning])->save();
    $this->deployment->forceFill(['state' => DeploymentState::Allocating])->save();

    gameOpsDispatch(ApplyLeasePhase::class, $this->deployment, FakeServerProvider::readyLease((string) $this->deployment->lease_id));

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Live)
        ->and($this->deployment->refresh()->state)->toBe(DeploymentState::InUse)
        ->and($this->handler->configured)->toHaveCount(1);
});

it('runs a manual server attached to a waiting session on its own credentials, never the provider\'s', function (): void {
    $waiting = MatchSession::factory()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);
    gameOpsLinkRosters($waiting);

    $manual = gameOpsDispatch(AttachManualServer::class, $waiting, new ManualServerInput('192.168.10.20', 27016, 'manual-rcon-secret', 'join'));

    expect($waiting->refresh()->state)->toBe(MatchSessionState::Live)
        ->and($manual->refresh()->state)->toBe(DeploymentState::InUse)
        ->and($this->handler->configured[0]['server']->port)->toBe(27016)
        ->and($this->handler->configured[0]['rconPassword'])->toBe('manual-rcon-secret')
        ->and($this->provider->credentialCalls)->toBe([]);
    Event::assertDispatched(MatchSessionLive::class, fn (MatchSessionLive $live): bool => $live->matchSessionId === $waiting->id
        && $live->connectHost === '192.168.10.20'
        && $live->tvPort === null
        && $live->serverPassword === 'join');
});

it('stops a TMT2 match left over from a lost server when the desk attaches a manual server', function (): void {
    $this->session->forceFill([
        'state' => MatchSessionState::Failed,
        'failure_reason' => FailureReason::ServerLost,
        'failed_at' => now(),
        'handler_match_id' => 'tmt-old',
        'webhook_token_hash' => SessionWebhookToken::hash('old'),
    ])->save();
    Queue::fake([ConfigureMatch::class]);

    gameOpsDispatch(AttachManualServer::class, $this->session, new ManualServerInput('192.168.10.20', 27015, 'manual-rcon-secret', null));

    $this->session->refresh();
    expect($this->session->state)->toBe(MatchSessionState::Configuring)
        ->and($this->session->handler_match_id)->toBeNull()
        ->and($this->session->webhook_token_hash)->toBeNull()
        ->and($this->session->failure_reason)->toBeNull()
        ->and($this->handler->aborted)->toBe(['tmt-old']);
});

it('releases the job for the delay Spawnpoint named while it fetches the credentials', function (): void {
    gameOpsLinkRosters($this->session);
    $exception = new ProviderUnavailable('Spawnpoint is busy.');
    $exception->retryAfterSeconds = 7;
    $this->provider->failNext($exception);

    $job = new ConfigureMatch($this->session->id);
    $queued = Mockery::mock(QueueJob::class);
    $queued->shouldReceive('release')->once()->with(7);
    $job->setJob($queued);

    $job->handle(app(ActionDispatcher::class), app(ServerProviders::class), app(MatchHandlerResolver::class));

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Configuring)
        ->and($this->handler->configured)->toBe([]);
});

it('does not fail a session that went live while the job was giving up', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Live])->save();

    (new ConfigureMatch($this->session->id))->failed(new HandlerUnavailable('TMT2 timed out.'));

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Live);
    Event::assertNotDispatched(MatchSessionFailed::class);
});

it('fails configuring when a manual server has no RCON password', function (): void {
    gameOpsLinkRosters($this->session);
    $this->deployment->forceFill(['provider' => DeploymentProvider::Manual, 'lease_id' => null, 'manual_secrets' => ['server_password' => 'join']])->save();

    ConfigureMatch::dispatch($this->session->id);

    expect($this->session->refresh()->failure_reason)->toBe(FailureReason::ConfigureFailed)
        ->and($this->session->failure_detail)->toBe('The manual server has no RCON password.')
        ->and($this->handler->configured)->toBe([]);
});

it('issues a long random token per call and compares only its hash, in constant time', function (): void {
    [$token, $hash] = SessionWebhookToken::issue();
    [$other] = SessionWebhookToken::issue();

    expect(strlen($token))->toBeGreaterThanOrEqual(54)
        ->and($token)->toMatch('/^[A-Za-z0-9_-]+$/')
        ->and($hash)->toBe(hash('sha256', $token))
        ->and($other)->not->toBe($token)
        ->and(SessionWebhookToken::matches($token, $hash))->toBeTrue()
        ->and(SessionWebhookToken::matches($other, $hash))->toBeFalse()
        ->and(SessionWebhookToken::matches('', $hash))->toBeFalse()
        ->and(SessionWebhookToken::matches($token, null))->toBeFalse();
});

it('stops the TMT2 match it created when recording it fails, so a retry never leaves an orphan', function (): void {
    gameOpsLinkRosters($this->session);
    $armed = true;
    Deployment::saving(function (Deployment $deployment) use (&$armed): void {
        if ($armed && $deployment->state === DeploymentState::InUse) {
            throw new RuntimeException('The database went away.');
        }
    });

    try {
        expect(fn () => ConfigureMatch::dispatch($this->session->id))->toThrow(RuntimeException::class, 'The database went away.');
    } finally {
        $armed = false;
    }

    expect($this->handler->aborted)->toBe(['tmt-1'])
        ->and($this->session->refresh()->state)->not->toBe(MatchSessionState::Live)
        ->and($this->session->handler_match_id)->toBeNull();
    Event::assertNotDispatched(MatchSessionLive::class);
});

it('sends a new webhook token with every configure, and stores the hash of the last one', function (): void {
    gameOpsLinkRosters($this->session);
    $this->handler->onConfigure(fn () => gameOpsAttachManualMidConfigure($this->session));

    Queue::fake([ConfigureMatch::class]);

    expect(gameOpsConfigureWithFollowUps($this->session->id))->toBe(1);

    $first = $this->handler->configured[0]['webhook']->headers[SessionWebhookToken::HEADER];
    $second = $this->handler->configured[1]['webhook']->headers[SessionWebhookToken::HEADER];
    $this->session->refresh();
    expect($this->handler->configured)->toHaveCount(2)
        ->and($second)->not->toBe($first)
        ->and(SessionWebhookToken::matches($second, $this->session->webhook_token_hash))->toBeTrue()
        ->and(SessionWebhookToken::matches($first, $this->session->webhook_token_hash))->toBeFalse();
});

it('drops a second configure while one runs for the same session, so no second TMT2 match is created (#422)', function (): void {
    gameOpsLinkRosters($this->session);
    $probe = new ConfigureMatch($this->session->id);
    $overlap = collect($probe->middleware())->first(fn (object $middleware): bool => $middleware instanceof WithoutOverlapping);

    expect($overlap)->toBeInstanceOf(WithoutOverlapping::class);

    // A running attempt holds the lock; the reconcile pushed the job again.
    $lock = Cache::lock($overlap->getLockKey($probe), 60);
    expect($lock->get())->toBeTrue();

    ConfigureMatch::dispatch($this->session->id);

    expect($this->handler->configured)->toBe([])
        ->and($this->session->refresh()->state)->toBe(MatchSessionState::Configuring);

    // The attempt ended; a later push goes through.
    $lock->release();
    ConfigureMatch::dispatch($this->session->id);

    expect($this->handler->configured)->toHaveCount(1)
        ->and($this->session->refresh()->state)->toBe(MatchSessionState::Live);
});

it('pushes a delayed configure for the new server when a manual one was attached mid-configure, without waiting for the reconcile (#422)', function (): void {
    gameOpsLinkRosters($this->session);
    $this->handler->onConfigure(fn () => gameOpsAttachManualMidConfigure($this->session));
    Queue::fake([ConfigureMatch::class]);

    // The attach's own push met the running attempt's lock in production and
    // was dropped; here the fake collects it.
    app()->call([new ConfigureMatch($this->session->id), 'handle']);

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Configuring)
        ->and($this->handler->aborted)->toBe(['tmt-1']);
    $delayed = Queue::pushed(ConfigureMatch::class, fn (ConfigureMatch $job): bool => $job->delay === 10);
    expect($delayed)->toHaveCount(1);

    // The delayed job finds the manual server ready and goes live on it.
    app()->call([$delayed->first(), 'handle']);

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Live)
        ->and($this->handler->configured[1]['server']->host)->toBe('192.168.10.20');
    // Not a loop: that attempt succeeded on the server it was given.
    expect(Queue::pushed(ConfigureMatch::class, fn (ConfigureMatch $job): bool => $job->delay === 10))->toHaveCount(1);
});

it('does not fail a session whose server changed under a rejected attempt, it pushes a delayed configure for the new server instead (#422)', function (): void {
    gameOpsLinkRosters($this->session);
    $this->handler->onConfigure(function (): void {
        gameOpsAttachManualMidConfigure($this->session);

        throw new HandlerRejected('TMT2 answered 400.');
    });
    Queue::fake([ConfigureMatch::class]);

    app()->call([new ConfigureMatch($this->session->id), 'handle']);

    expect($this->session->refresh()->state)->toBe(MatchSessionState::Configuring)
        ->and($this->session->failure_reason)->toBeNull();
    Event::assertNotDispatched(MatchSessionFailed::class);
    expect(Queue::pushed(ConfigureMatch::class, fn (ConfigureMatch $job): bool => $job->delay === 10))->toHaveCount(1);
});

/**
 * Runs a configure attempt the way a worker would, without the sync queue
 * swallowing the follow-up: the pushes the attempt makes are collected, the
 * attach's own push is treated as dropped by the attempt's lock, and the
 * delayed push is run next.
 * Returns how many delayed pushes it ran.
 */
function gameOpsConfigureWithFollowUps(string $sessionId): int
{
    $followUps = 0;
    $job = new ConfigureMatch($sessionId);

    for ($round = 0; $round < 3; $round++) {
        app()->call([$job, 'handle']);
        $delayed = Queue::pushed(ConfigureMatch::class, fn (ConfigureMatch $pushed): bool => $pushed->delay === 10)->values();

        if ($delayed->count() <= $followUps) {
            break;
        }

        $job = $delayed[$followUps];
        $followUps++;
    }

    return $followUps;
}

/**
 * The desk attaches a manual server while a configure attempt is running. The
 * push the attach makes is taken by a worker at once and dropped by the running
 * attempt's lock; the fake queue never takes it, so its unique lock is freed
 * here, as a worker would.
 */
function gameOpsAttachManualMidConfigure(MatchSession $session): void
{
    gameOpsDispatch(AttachManualServer::class, $session, new ManualServerInput('192.168.10.20', 27016, 'manual-rcon-secret', 'join'));
    Cache::lock(UniqueLock::getKey(new ConfigureMatch($session->id)))->forceRelease();
}

it('fails a configure whose session no longer has two sides, without calling TMT2 (#424)', function (): void {
    $this->session->forceFill(['sides' => [array_values($this->session->sides)[0]]])->save();

    ConfigureMatch::dispatch($this->session->id);

    expect($this->handler->configured)->toBe([])
        ->and($this->session->refresh()->state)->toBe(MatchSessionState::Failed)
        ->and($this->session->failure_reason)->toBe(FailureReason::ConfigureFailed)
        ->and($this->session->failure_detail)->toContain('exactly two sides');
});

it('hands the handler the mode\'s server commands as they are when the match is configured (#806)', function (): void {
    gameOpsLinkRosters($this->session);
    $this->mode->forceFill(['server_commands' => ['game_type 0', 'game_mode 2', 'mp_maxrounds 16']])->save();

    ConfigureMatch::dispatch($this->session->id);

    expect($this->handler->configured[0]['spec']->serverCommands)->toBe(['game_type 0', 'game_mode 2', 'mp_maxrounds 16']);
});

it('hands the handler no server commands for a mode without any', function (): void {
    gameOpsLinkRosters($this->session);

    ConfigureMatch::dispatch($this->session->id);

    expect($this->handler->configured[0]['spec']->serverCommands)->toBe([]);
});
