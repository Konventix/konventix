<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\DeploymentDestroyed;
use Konventix\GameOps\Events\MatchSessionResultReported;
use Konventix\GameOps\Events\SessionRecovered;
use Konventix\GameOps\Events\SessionUnhealthy;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Jobs\ReleaseLease;
use Konventix\GameOps\Jobs\RequestLease;
use Konventix\GameOps\Matches\HandlerRejected;
use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Matches\HandlerReportKind;
use Konventix\GameOps\Matches\HandlerState;
use Konventix\GameOps\Matches\HandlerUnavailable;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\LeaseUnconfirmed;
use Konventix\GameOps\Servers\Testing\FakeServerProvider;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    ['game' => $this->game, 'mode' => $this->mode] = gameOpsStage();
    $this->provider = gameOpsFakeProvider();
    $this->handler = gameOpsFakeHandler();
    $this->live = MatchSession::factory()->live()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);
    $this->inUse = Deployment::factory()->inUse()->create(['match_session_id' => $this->live->id]);
    $this->provider->setStatus((string) $this->inUse->lease_id, FakeServerProvider::readyLease((string) $this->inUse->lease_id, [], $this->inUse->allocated_at));
    Event::fake([SessionUnhealthy::class, SessionRecovered::class]);
});

it('stamps a live session seen when TMT2 still knows its match', function (): void {
    $this->live->forceFill(['last_handler_seen_at' => now()->subMinutes(5)])->save();

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->handler->stateCalls)->toBe([$this->live->handler_match_id])
        ->and($this->live->refresh()->last_handler_seen_at?->diffInSeconds(now(), true))->toBeLessThan(5.0);
});

it('flags a session unhealthy after ten silent minutes and clears it on the next sign', function (): void {
    $this->live->forceFill(['last_handler_seen_at' => now()->subMinutes(11)])->save();
    $this->handler->failNext(new HandlerUnavailable('TMT2 timed out.'));

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->live->refresh()->unhealthy_since)->not->toBeNull()
        ->and($this->live->state)->toBe(MatchSessionState::Live);
    Event::assertDispatchedTimes(SessionUnhealthy::class, 1);

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->live->refresh()->unhealthy_since)->toBeNull();
    Event::assertDispatchedTimes(SessionRecovered::class, 1);
});

it('takes a match TMT2 lists as finished or stopped for no sign of life, so a lost MATCH_END reaches the desk', function (string $state): void {
    $seen = now()->subMinutes(11)->startOfSecond();
    $this->live->forceFill(['last_handler_seen_at' => $seen])->save();
    $this->handler->setState((string) $this->live->handler_match_id, new HandlerState(true, $state, finished: true));

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    $this->live->refresh();

    expect($this->live->last_handler_seen_at?->getTimestamp())->toBe($seen->getTimestamp())
        ->and($this->live->handler_misses)->toBe(0)
        ->and($this->live->unhealthy_since)->not->toBeNull()
        ->and($this->live->state)->toBe(MatchSessionState::Live);
    Event::assertDispatchedTimes(SessionUnhealthy::class, 1);
})->with([
    'finished' => ['FINISHED'],
    'stopped mid-map' => ['MATCH_MAP'],
]);

it('hands a match to the desk when TMT2 lost it on two ticks in a row, and keeps the server', function (): void {
    $this->handler->setState((string) $this->live->handler_match_id, new HandlerState(false, null));

    $this->artisan('game-ops:reconcile')->assertSuccessful();
    expect($this->live->refresh()->state)->toBe(MatchSessionState::Live)
        ->and($this->live->handler_misses)->toBe(1);

    $this->artisan('game-ops:reconcile')->assertSuccessful();
    expect($this->live->refresh()->state)->toBe(MatchSessionState::Failed)
        ->and($this->live->failure_reason)->toBe(FailureReason::HandlerLost)
        ->and($this->inUse->refresh()->state)->toBe(DeploymentState::InUse)
        ->and($this->provider->released)->toBe([]);
});

it('renews a lease that runs out within thirty minutes to the time used plus the mode TTL', function (): void {
    $allocated = now()->subMinutes(100)->toImmutable();
    $this->inUse->forceFill(['allocated_at' => $allocated, 'expires_at' => now()->addMinutes(20)])->save();
    // The lease-status pass runs first and keeps what Spawnpoint says, so
    // Spawnpoint has to agree that this lease runs out in twenty minutes.
    $this->provider->setStatus((string) $this->inUse->lease_id, FakeServerProvider::readyLease((string) $this->inUse->lease_id, [], $allocated));

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    [$leaseId, $total] = $this->provider->renewed[0];
    expect($leaseId)->toBe($this->inUse->lease_id)
        ->and($total)->toBeGreaterThanOrEqual(6000 + 7200)->toBeLessThan(6000 + 7200 + 5)
        ->and($this->inUse->refresh()->expires_at?->getTimestamp())->toBe($allocated->addSeconds($total)->getTimestamp());
});

it('leaves a lease with time to spare alone', function (): void {
    $this->inUse->forceFill(['expires_at' => now()->addMinutes(90)])->save();

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->provider->renewed)->toBe([]);
});

it('returns the server of a session that failed before it ever went live, after thirty minutes', function (): void {
    $stuck = MatchSession::factory()->failed(FailureReason::ConfigureFailed)->create([
        'game_id' => $this->game->id,
        'game_mode_id' => $this->mode->id,
        'failed_at' => now()->subMinutes(31),
    ]);
    $held = Deployment::factory()->ready()->create(['match_session_id' => $stuck->id]);
    $fresh = MatchSession::factory()->failed(FailureReason::ConfigureFailed)->create([
        'game_id' => $this->game->id,
        'game_mode_id' => $this->mode->id,
        'failed_at' => now()->subMinutes(5),
    ]);
    $kept = Deployment::factory()->ready()->create(['match_session_id' => $fresh->id]);
    foreach ([$held, $kept] as $deployment) {
        $this->provider->setStatus((string) $deployment->lease_id, FakeServerProvider::readyLease((string) $deployment->lease_id));
    }

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($held->refresh()->state)->toBe(DeploymentState::Released)
        ->and($kept->refresh()->state)->toBe(DeploymentState::Ready);
});

it('applies the phase it reads for every deployment that holds or awaits a server', function (): void {
    Queue::fake([ConfigureMatch::class]);
    $session = MatchSession::factory()->provisioning()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);
    $allocating = Deployment::factory()->create(['match_session_id' => $session->id]);
    $this->provider->setStatus((string) $allocating->lease_id, FakeServerProvider::readyLease((string) $allocating->lease_id));

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($allocating->refresh()->state)->toBe(DeploymentState::Ready)
        ->and($session->refresh()->state)->toBe(MatchSessionState::Configuring);
    Queue::assertPushed(ConfigureMatch::class);
});

it('queues the return of a releasing deployment again while Spawnpoint still holds the lease', function (): void {
    Queue::fake([ReleaseLease::class]);
    $session = MatchSession::factory()->create(['state' => MatchSessionState::Ended, 'game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);
    $releasing = Deployment::factory()->ready()->create(['match_session_id' => $session->id, 'state' => DeploymentState::Releasing]);
    $this->provider->setStatus((string) $releasing->lease_id, FakeServerProvider::readyLease((string) $releasing->lease_id));

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($releasing->refresh()->state)->toBe(DeploymentState::Releasing);
    Queue::assertPushed(ReleaseLease::class, fn (ReleaseLease $job): bool => $job->deploymentId === $releasing->id);
});

it('ends a releasing deployment whose lease is gone', function (): void {
    Event::fake([DeploymentDestroyed::class, SessionUnhealthy::class, SessionRecovered::class]);
    $session = MatchSession::factory()->create(['state' => MatchSessionState::Ended, 'game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);
    $releasing = Deployment::factory()->ready()->create(['match_session_id' => $session->id, 'state' => DeploymentState::Releasing]);
    $this->provider->setStatus((string) $releasing->lease_id, null);

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($releasing->refresh()->state)->toBe(DeploymentState::Released);
    Event::assertDispatched(DeploymentDestroyed::class, fn (DeploymentDestroyed $event): bool => $event->competitionMatchId === $session->competition_match_id);
});

it('leaves a brand alone that switched the module off', function (): void {
    $this->live->forceFill(['last_handler_seen_at' => now()->subMinutes(30)])->save();
    $this->inUse->forceFill(['expires_at' => now()->addMinutes(5)])->save();
    $this->provider->setStatus((string) $this->inUse->lease_id, null);
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->handler->stateCalls)->toBe([])
        ->and($this->provider->statusCalls)->toBe([])
        ->and($this->provider->renewed)->toBe([])
        ->and($this->live->refresh()->state)->toBe(MatchSessionState::Live)
        ->and($this->inUse->refresh()->state)->toBe(DeploymentState::InUse);
});

it('does not ask for a renewal that buys no real time, as with a mode TTL under the renewal window', function (): void {
    Carbon::setTestNow(now()->startOfSecond());
    $this->mode->forceFill(['ttl_seconds' => 600])->save();
    $allocated = now()->subMinutes(5)->toImmutable();
    $this->inUse->forceFill(['allocated_at' => $allocated, 'expires_at' => $allocated->addSeconds(600)])->save();
    $this->provider->setStatus((string) $this->inUse->lease_id, FakeServerProvider::readyLease((string) $this->inUse->lease_id, [], $allocated, 600));

    $this->artisan('game-ops:reconcile')->assertSuccessful();
    expect($this->provider->renewed)->toHaveCount(1);

    Carbon::setTestNow(now()->addMinute());
    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->provider->renewed)->toHaveCount(1);
});

it('logs a handler that refuses the liveness probe, and stays silent about the payload', function (): void {
    Log::spy();
    $this->handler->failNext(new HandlerRejected('TMT2 refused the token.'));

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => ($context['problem'] ?? null) === 'TMT2 refused the token.' && $context['session_id'] === $this->live->id)->once();
});

it('caps a renewal at the template maximum, and never asks again once the lease sits at the cap', function (): void {
    Carbon::setTestNow(now()->startOfSecond());
    // Five hours in, twenty minutes left of 19 000 s; the mode would add 7 200 s
    // to the 18 000 s used, but the template (21 600 s) stops it.
    $allocated = now()->subHours(5)->toImmutable();
    $this->inUse->forceFill(['allocated_at' => $allocated, 'expires_at' => $allocated->addSeconds(19200)])->save();
    $this->provider->setStatus((string) $this->inUse->lease_id, FakeServerProvider::readyLease((string) $this->inUse->lease_id, [], $allocated, 19200));

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->provider->renewed)->toBe([[(string) $this->inUse->lease_id, 21600]])
        ->and($this->inUse->refresh()->expires_at?->getTimestamp())->toBe($allocated->addSeconds(21600)->getTimestamp());

    $this->provider->setStatus((string) $this->inUse->lease_id, FakeServerProvider::readyLease((string) $this->inUse->lease_id, [], $allocated, 21600));
    Carbon::setTestNow(now()->addHours(0)->addMinutes(40));
    $this->artisan('game-ops:reconcile')->assertSuccessful();
    Carbon::setTestNow(now()->addMinute());
    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->provider->renewed)->toHaveCount(1);
});

it('makes no renewal call at all for a lease that already sits at the template maximum', function (): void {
    Carbon::setTestNow(now()->startOfSecond());
    $allocated = now()->subMinutes(350)->toImmutable();
    $this->inUse->forceFill(['allocated_at' => $allocated, 'expires_at' => $allocated->addSeconds(21600)])->save();
    $this->provider->setStatus((string) $this->inUse->lease_id, FakeServerProvider::readyLease((string) $this->inUse->lease_id, [], $allocated, 21600));

    $this->artisan('game-ops:reconcile')->assertSuccessful();
    Carbon::setTestNow(now()->addMinute());
    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->provider->renewed)->toBe([]);
});

it('pushes the lease request again for a requested deployment that never got a lease, after ten minutes', function (): void {
    Queue::fake([RequestLease::class]);
    $deployment = fn (MatchSessionState $state, int $ageMinutes, ?string $leaseId = null, DeploymentProvider $provider = DeploymentProvider::Spawnpoint): Deployment => Deployment::factory()->create([
        'match_session_id' => MatchSession::factory()->create([
            'game_id' => $this->game->id,
            'game_mode_id' => $this->mode->id,
            'state' => $state,
        ])->id,
        'provider' => $provider,
        'state' => DeploymentState::Requested,
        'lease_id' => $leaseId,
        'created_at' => now()->subMinutes($ageMinutes),
    ]);

    $lost = $deployment(MatchSessionState::Provisioning, 11);
    $fresh = $deployment(MatchSessionState::Provisioning, 5);
    $cancelled = $deployment(MatchSessionState::Cancelled, 11);
    // The request already reached Spawnpoint (it has a lease id), and a manual
    // server never asks for one: neither is the reconcile's to push again.
    $leased = $deployment(MatchSessionState::Provisioning, 11, 'lease-already-granted');
    $manual = $deployment(MatchSessionState::Provisioning, 11, null, DeploymentProvider::Manual);

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    Queue::assertPushed(RequestLease::class, 1);
    Queue::assertPushed(RequestLease::class, fn (RequestLease $job): bool => $job->deploymentId === $lost->id);
});

it('pushes the configure job again for a configuring session whose server is ready, after ten minutes', function (): void {
    Queue::fake([ConfigureMatch::class]);
    $configuring = function (int $ageMinutes, DeploymentState $deploymentState = DeploymentState::Ready): MatchSession {
        $session = MatchSession::factory()->configuring()->create([
            'game_id' => $this->game->id,
            'game_mode_id' => $this->mode->id,
            'updated_at' => now()->subMinutes($ageMinutes),
        ]);
        $deployment = Deployment::factory()->ready()->create(['match_session_id' => $session->id, 'state' => $deploymentState]);
        // The lease-status pass runs in the same reconcile and must read a
        // lease that is still there, or it would fail the session itself.
        $this->provider->setStatus((string) $deployment->lease_id, FakeServerProvider::readyLease((string) $deployment->lease_id));

        return $session;
    };

    $stale = $configuring(11);
    $fresh = $configuring(5);
    $released = $configuring(11, DeploymentState::Released);

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    Queue::assertPushed(ConfigureMatch::class, 1);
    Queue::assertPushed(ConfigureMatch::class, fn (ConfigureMatch $job): bool => $job->sessionId === $stale->id);
});

it('moves the resume window with the config key', function (): void {
    Queue::fake([ConfigureMatch::class]);
    config()->set('game-ops.resume_after_minutes', 30);
    $session = MatchSession::factory()->configuring()->create([
        'game_id' => $this->game->id,
        'game_mode_id' => $this->mode->id,
        'updated_at' => now()->subMinutes(20),
    ]);
    $deployment = Deployment::factory()->ready()->create(['match_session_id' => $session->id]);
    $this->provider->setStatus((string) $deployment->lease_id, FakeServerProvider::readyLease((string) $deployment->lease_id));

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    Queue::assertNotPushed(ConfigureMatch::class);

    // Past the configured window the same session is pushed.
    Carbon::setTestNow(now()->addMinutes(11));
    $this->artisan('game-ops:reconcile')->assertSuccessful();

    Queue::assertPushed(ConfigureMatch::class, fn (ConfigureMatch $job): bool => $job->sessionId === $session->id);
});

it('resumes sooner when the config key shortens the window', function (): void {
    Queue::fake([ConfigureMatch::class]);
    config()->set('game-ops.resume_after_minutes', 3);
    $session = MatchSession::factory()->configuring()->create([
        'game_id' => $this->game->id,
        'game_mode_id' => $this->mode->id,
        'updated_at' => now()->subMinutes(5),
    ]);
    $deployment = Deployment::factory()->ready()->create(['match_session_id' => $session->id]);
    $this->provider->setStatus((string) $deployment->lease_id, FakeServerProvider::readyLease((string) $deployment->lease_id));

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    Queue::assertPushed(ConfigureMatch::class, fn (ConfigureMatch $job): bool => $job->sessionId === $session->id);
});

it('runs the liveness probe after the lease, renewal and reclaim passes, so a slow TMT2 cannot delay them (#424)', function (): void {
    $seen = null;
    $this->handler->onState(function () use (&$seen): void {
        $seen = ['statusReads' => count($this->provider->statusCalls), 'renewals' => count($this->provider->renewed)];
    });
    // The in-use lease runs out within thirty minutes, so renewal has work.
    $allocated = now()->subMinutes(100)->toImmutable();
    $this->inUse->forceFill(['allocated_at' => $allocated, 'expires_at' => now()->addMinutes(20)])->save();
    $this->provider->setStatus((string) $this->inUse->lease_id, FakeServerProvider::readyLease((string) $this->inUse->lease_id, [], $allocated));

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($seen)->not->toBeNull()
        ->and($seen['statusReads'])->toBeGreaterThan(0)
        ->and($seen['renewals'])->toBe(1);
});

it('keeps a live match on a single 404 that is not Spawnpoint\'s own answer (C2)', function (): void {
    $this->provider->failNext(new LeaseUnconfirmed('Spawnpoint status: a 404 that is not Spawnpoint\'s own "lease not found".'));

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->inUse->refresh()->state)->toBe(DeploymentState::InUse)
        ->and($this->inUse->lease_misses)->toBe(1)
        ->and($this->live->refresh()->state)->toBe(MatchSessionState::Live)
        ->and($this->handler->aborted)->toBe([]);
});

it('ends a live match at once on Spawnpoint\'s own lease-not-found, as a lost server before the stored expiry (C2)', function (): void {
    $this->provider->setStatus((string) $this->inUse->lease_id, null);

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->inUse->refresh()->state)->toBe(DeploymentState::Failed)
        ->and($this->live->refresh()->state)->toBe(MatchSessionState::Failed)
        ->and($this->live->failure_reason)->toBe(FailureReason::ServerLost)
        ->and($this->handler->aborted)->toBe([$this->live->handler_match_id]);
});

it('ends a live match on two unconfirmed 404s on two ticks in a row (C2)', function (): void {
    $this->provider->failNext(new LeaseUnconfirmed('unconfirmed'));
    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->live->refresh()->state)->toBe(MatchSessionState::Live);

    $this->provider->failNext(new LeaseUnconfirmed('unconfirmed'));
    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->inUse->refresh()->state->holdsServer())->toBeFalse()
        ->and($this->live->refresh()->state)->toBe(MatchSessionState::Failed)
        ->and($this->live->failure_reason)->toBe(FailureReason::ServerLost);
});

it('starts counting again when the lease answers between two unconfirmed 404s (C2)', function (): void {
    $this->provider->failNext(new LeaseUnconfirmed('unconfirmed'));
    $this->artisan('game-ops:reconcile')->assertSuccessful();
    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->inUse->refresh()->lease_misses)->toBe(0);

    $this->provider->failNext(new LeaseUnconfirmed('unconfirmed'));
    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->inUse->refresh()->state)->toBe(DeploymentState::InUse)
        ->and($this->inUse->lease_misses)->toBe(1)
        ->and($this->live->refresh()->state)->toBe(MatchSessionState::Live);
});

it('calls a vanished lease expired only once its stored expiry has passed (C2)', function (): void {
    $this->inUse->forceFill(['expires_at' => now()->subMinute()])->save();
    $this->provider->setStatus((string) $this->inUse->lease_id, null);

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->inUse->refresh()->state)->toBe(DeploymentState::Expired)
        ->and($this->live->refresh()->failure_reason)->toBe(FailureReason::LeaseExpired);
});

it('reads the result of a match TMT2 lists as finished when its webhook was lost, and records it once (D-GOP-34)', function (): void {
    Event::fake([MatchSessionResultReported::class, SessionUnhealthy::class, SessionRecovered::class]);
    [$a, $b] = array_column($this->live->sides, 'entrant_id');
    $this->handler->setState((string) $this->live->handler_match_id, new HandlerState(true, 'FINISHED', finished: true));
    $this->handler->setResult((string) $this->live->handler_match_id, new HandlerReport(HandlerReportKind::MatchEnd, [$a => 2, $b => 0], $a, [], CarbonImmutable::now()));

    $this->artisan('game-ops:reconcile')->assertSuccessful();
    $this->artisan('game-ops:reconcile')->assertSuccessful();

    $this->live->refresh();
    expect($this->live->state)->toBe(MatchSessionState::Ended)
        ->and($this->live->result['scores'])->toBe([$a => 2, $b => 0])
        ->and($this->live->result['winner_entrant_id'])->toBe($a)
        ->and($this->handler->resultCalls)->toBe([$this->live->handler_match_id])
        ->and($this->provider->released)->toBe([$this->inUse->lease_id]);
    Event::assertDispatchedTimes(MatchSessionResultReported::class, 1);
    Event::assertNotDispatched(SessionUnhealthy::class);
});

it('records no result whose sides are not the session\'s, and leaves the session to the unhealthy threshold', function (): void {
    Event::fake([MatchSessionResultReported::class, SessionUnhealthy::class, SessionRecovered::class]);
    [$a] = array_column($this->live->sides, 'entrant_id');
    $this->live->forceFill(['last_handler_seen_at' => now()->subMinutes(11)])->save();
    $this->handler->setState((string) $this->live->handler_match_id, new HandlerState(true, 'FINISHED', finished: true));
    $this->handler->setResult((string) $this->live->handler_match_id, new HandlerReport(HandlerReportKind::MatchEnd, [$a => 2, '01JSTRANGER000000000000000' => 0], $a, [], CarbonImmutable::now()));

    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($this->live->refresh()->state)->toBe(MatchSessionState::Live)
        ->and($this->live->unhealthy_since)->not->toBeNull();
    Event::assertNotDispatched(MatchSessionResultReported::class);
});
