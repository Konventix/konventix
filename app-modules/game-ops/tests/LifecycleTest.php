<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\Competition\Events\MatchFinished;
use Konventix\GameOps\Actions\AbandonSession;
use Konventix\GameOps\Actions\ApplyLeasePhase;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\DeploymentDestroyed;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\GameOps\Events\MatchSessionResultReported;
use Konventix\GameOps\Jobs\HandleHandlerWebhook;
use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Matches\HandlerReportKind;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\Lease;
use Konventix\GameOps\Servers\LeasePhase;
use Konventix\GameOps\Servers\Testing\FakeServerProvider;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    ['game' => $this->game, 'mode' => $this->mode] = gameOpsStage();
    $this->provider = gameOpsFakeProvider();
    $this->handler = gameOpsFakeHandler();
    Event::fake([MatchSessionLive::class, MatchSessionResultReported::class, DeploymentDestroyed::class, MatchSessionFailed::class]);
});

it('runs a match from MatchScheduled to DeploymentDestroyed on the fakes', function (): void {
    $event = gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['scheduledAt' => now()->addMinutes(5)->toIso8601String()]);

    event($event);
    $session = MatchSession::withoutBrandScope()->sole();
    gameOpsLinkRosters($session);

    $this->artisan('game-ops:tick')->assertSuccessful();

    $deployment = $session->refresh()->currentDeployment();
    expect($session->state)->toBe(MatchSessionState::Provisioning)
        ->and($deployment?->state)->toBe(DeploymentState::Allocating);

    $this->provider->setStatus((string) $deployment?->lease_id, FakeServerProvider::readyLease((string) $deployment?->lease_id));
    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($session->refresh()->state)->toBe(MatchSessionState::Live);
    Event::assertDispatched(MatchSessionLive::class, fn (MatchSessionLive $live): bool => $live->competitionMatchId === $event->matchId);

    [$a, $b] = $event->entrantIds;
    HandleHandlerWebhook::dispatch($session->id, (new HandlerReport(
        HandlerReportKind::MatchEnd,
        [$a => 1, $b => 0],
        $a,
        [['name' => 'de_mirage', 'scores' => [$a => 13, $b => 4]]],
        CarbonImmutable::now(),
    ))->toArray());

    expect($session->refresh()->state)->toBe(MatchSessionState::Ended)
        ->and($deployment?->refresh()->state)->toBe(DeploymentState::Released)
        ->and($this->provider->released)->toBe([$deployment?->lease_id]);
    Event::assertDispatched(MatchSessionResultReported::class, fn (MatchSessionResultReported $r): bool => $r->competitionMatchId === $event->matchId
        && $r->winnerEntrantId === $a);
    Event::assertDispatched(DeploymentDestroyed::class, fn (DeploymentDestroyed $d): bool => $d->competitionMatchId === $event->matchId);
    Event::assertNotDispatched(MatchSessionFailed::class);
});

it('leaves no server held, whichever way a running match ends', function (string $exit): void {
    $session = MatchSession::factory()->live()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);
    $deployment = Deployment::factory()->inUse()->create(['match_session_id' => $session->id]);
    [$a, $b] = array_column($session->sides, 'entrant_id');
    $report = fn (HandlerReportKind $kind): array => (new HandlerReport($kind, [$a => 1, $b => 0], $a, [], CarbonImmutable::now()))->toArray();
    $lease = fn (LeasePhase $phase): Lease => new Lease((string) $deployment->lease_id, $phase, [], 7200, null, null, null, null);

    match ($exit) {
        'match end' => HandleHandlerWebhook::dispatch($session->id, $report(HandlerReportKind::MatchEnd)),
        'stopped in TMT2' => HandleHandlerWebhook::dispatch($session->id, $report(HandlerReportKind::Stopped)),
        'finished by hand' => event(new MatchFinished($session->competition_match_id, $session->competition_id, $this->brand->id, $a, [$a => 1, $b => 0], now()->toIso8601String())),
        'retracted' => event(new MatchCancelled($session->competition_match_id, $session->competition_id, $this->brand->id, 'redrawn', now()->toIso8601String())),
        'abandoned' => gameOpsDispatch(AbandonSession::class, $session),
        'lease expired' => gameOpsDispatch(ApplyLeasePhase::class, $deployment, $lease(LeasePhase::Expired)),
        'server lost' => gameOpsDispatch(ApplyLeasePhase::class, $deployment, $lease(LeasePhase::Failed)),
    };

    $held = Deployment::withoutBrandScope()
        ->where('match_session_id', $session->id)
        ->whereIn('state', [DeploymentState::Requested, DeploymentState::Allocating, DeploymentState::Ready, DeploymentState::InUse, DeploymentState::Releasing])
        ->exists();

    expect($held)->toBeFalse()
        ->and($this->provider->released)->toContain($deployment->lease_id)
        ->and($session->refresh()->state)->toBeIn([MatchSessionState::Ended, MatchSessionState::Cancelled, MatchSessionState::Failed]);
})->with(['match end', 'stopped in TMT2', 'finished by hand', 'retracted', 'abandoned', 'lease expired', 'server lost']);

it('ends the reopened session of a replayed match when the desk records the replay (#421)', function (): void {
    $event = gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['scheduledAt' => now()->addMinutes(5)->toIso8601String()]);
    [$a, $b] = $event->entrantIds;
    $finished = fn (): MatchFinished => new MatchFinished($event->matchId, $event->competitionId, $this->brand->id, $a, [$a => 1, $b => 0], now()->toIso8601String());

    event($event);
    $session = MatchSession::withoutBrandScope()->sole();
    $session->forceFill(['state' => MatchSessionState::Live, 'handler_match_id' => 'tmt-first', 'live_at' => now()])->save();
    $first = Deployment::factory()->inUse()->create(['match_session_id' => $session->id, 'attempt' => 1]);

    // The first play-through: the desk records the result before TMT2 does.
    event($finished());

    expect($session->refresh()->state)->toBe(MatchSessionState::Ended)
        ->and($this->provider->released)->toBe([$first->lease_id]);

    // A correction voids the match; Competition announces it again and
    // GameOps reopens the session for the replay (D-GOP-11).
    event($event);

    expect($session->refresh()->state)->toBe(MatchSessionState::Waiting)
        ->and($session->attempt)->toBe(2);

    $session->forceFill(['state' => MatchSessionState::Live, 'handler_match_id' => 'tmt-second', 'live_at' => now()])->save();
    $second = Deployment::factory()->inUse()->create(['match_session_id' => $session->id, 'attempt' => 2]);

    // Since #421 Competition emits MatchFinished again for the hand-recorded
    // replay, so the reopened session ends instead of holding its server to
    // the template maximum.
    event($finished());

    expect($session->refresh()->state)->toBe(MatchSessionState::Ended)
        ->and($second->refresh()->state)->toBe(DeploymentState::Released)
        ->and($this->provider->released)->toBe([$first->lease_id, $second->lease_id])
        ->and($this->handler->aborted)->toBe(['tmt-first', 'tmt-second']);
});

it('does nothing at all for a brand that never switched the module on', function (): void {
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));

    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['scheduledAt' => now()->addMinute()->toIso8601String()]));
    $this->artisan('game-ops:tick')->assertSuccessful();
    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect(MatchSession::withoutBrandScope()->count())->toBe(0)
        ->and($this->provider->acquired)->toBe([])
        ->and($this->handler->configured)->toBe([]);
});
