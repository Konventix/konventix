<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\GameOps\Actions\AbandonSession;
use Konventix\GameOps\Actions\EndSession;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\MatchSessionClosed;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;

/*
 * #423: Competition's desk badge must follow the session. GameOps says so
 * when a session stops being automated — the desk abandons it, Competition
 * retracts the match, or a pool-failed session is reset to waiting — so the
 * badge of the failure it carried can go. Every path announces after commit,
 * once, and only for a session that actually moved.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    ['game' => $this->game, 'mode' => $this->mode] = gameOpsStage();
    gameOpsFakeProvider();
    gameOpsFakeHandler();
    Event::fake([MatchSessionClosed::class, MatchSessionFailed::class]);
});

it('announces the close of a session the desk abandons', function (): void {
    $session = MatchSession::factory()->live()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);
    Deployment::factory()->inUse()->create(['match_session_id' => $session->id]);

    gameOpsDispatch(AbandonSession::class, $session);

    expect($session->refresh()->state)->toBe(MatchSessionState::Cancelled);
    Event::assertDispatchedTimes(MatchSessionClosed::class, 1);
    Event::assertDispatched(MatchSessionClosed::class, fn (MatchSessionClosed $closed): bool => $closed->reason === 'abandoned'
        && $closed->matchSessionId === $session->id
        && $closed->competitionMatchId === $session->competition_match_id
        && $closed->brandId === $this->brand->id);
});

it('announces a retraction by Competition as cancelled', function (): void {
    $session = MatchSession::factory()->live()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);
    Deployment::factory()->inUse()->create(['match_session_id' => $session->id]);

    event(new MatchCancelled($session->competition_match_id, $session->competition_id, $this->brand->id, 'redrawn', now()->toIso8601String()));

    Event::assertDispatchedTimes(MatchSessionClosed::class, 1);
    Event::assertDispatched(MatchSessionClosed::class, fn (MatchSessionClosed $closed): bool => $closed->reason === 'cancelled'
        && $closed->matchSessionId === $session->id);
});

it('announces nothing for a session that is already over', function (): void {
    $session = MatchSession::factory()->create([
        'game_id' => $this->game->id,
        'game_mode_id' => $this->mode->id,
        'state' => MatchSessionState::Ended,
    ]);

    gameOpsDispatch(AbandonSession::class, $session);
    event(new MatchCancelled($session->competition_match_id, $session->competition_id, $this->brand->id, 'voided', now()->toIso8601String()));

    expect($session->refresh()->state)->toBe(MatchSessionState::Ended);
    Event::assertNotDispatched(MatchSessionClosed::class);
});

it('announces a reset when a session that failed on its pool goes back to waiting', function (): void {
    $event = gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['bestOf' => 3, 'mapPool' => ['de_mirage', 'de_nuke']]);

    event($event);

    $session = MatchSession::withoutBrandScope()->sole();
    expect($session->state)->toBe(MatchSessionState::Failed);
    Event::assertNotDispatched(MatchSessionClosed::class);

    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, [
        'matchId' => $event->matchId,
        'bestOf' => 3,
        'mapPool' => ['de_mirage', 'de_nuke', 'de_inferno'],
    ]));

    expect($session->refresh()->state)->toBe(MatchSessionState::Waiting);
    Event::assertDispatchedTimes(MatchSessionClosed::class, 1);
    Event::assertDispatched(MatchSessionClosed::class, fn (MatchSessionClosed $closed): bool => $closed->reason === 'reset'
        && $closed->matchSessionId === $session->id
        && $closed->competitionMatchId === $event->matchId
        && $closed->brandId === $this->brand->id);
});

it('announces nothing when a waiting session is announced again', function (): void {
    $event = gameOpsScheduled($this->brand->id, $this->game, $this->mode);

    event($event);
    event($event);

    expect(MatchSession::withoutBrandScope()->sole()->state)->toBe(MatchSessionState::Waiting);
    Event::assertNotDispatched(MatchSessionClosed::class);
});

it('announces no reset for a session that failed for another reason, however often it is announced again', function (FailureReason $reason, bool $withDeployment): void {
    $session = MatchSession::factory()->failed($reason)->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);

    if ($withDeployment) {
        Deployment::factory()->create(['match_session_id' => $session->id]);
    }

    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['matchId' => $session->competition_match_id]));

    expect($session->refresh()->state)->toBe(MatchSessionState::Failed)
        ->and($session->failure_reason)->toBe($reason);
    Event::assertNotDispatched(MatchSessionClosed::class);
})->with([
    'a lease that ran out' => [FailureReason::LeaseExpired, false],
    'a configure failure after a server was given' => [FailureReason::ConfigureFailed, true],
]);

it('announces a match that finished before its session went live as cancelled', function (): void {
    $session = MatchSession::factory()->configuring()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);
    Deployment::factory()->ready()->create(['match_session_id' => $session->id]);

    gameOpsDispatch(EndSession::class, $session);

    expect($session->refresh()->state)->toBe(MatchSessionState::Cancelled);
    Event::assertDispatchedTimes(MatchSessionClosed::class, 1);
    Event::assertDispatched(MatchSessionClosed::class, fn (MatchSessionClosed $closed): bool => $closed->reason === 'cancelled'
        && $closed->matchSessionId === $session->id);
});
