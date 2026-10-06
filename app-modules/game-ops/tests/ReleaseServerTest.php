<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\GameOps\Actions\ReleaseServer;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\DeskAffordances;
use Konventix\GameOps\Sessions\IllegalSessionTransition;

/**
 * The desk's "Release server" (spec §11, final review M2): the server goes
 * back and the session never strands — a session that still needed the
 * server fails `server_lost`, so retry and manual server are offered, and a
 * live one's TMT2 match is stopped.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    [$this->operator, $this->desk] = gameOpsConsole($this->brand, [
        'platform.access-admin', 'game-ops.view-sessions', 'game-ops.operate-sessions',
    ]);
    $this->admin = "http://{$this->operator->admin_host}/admin";
    $this->provider = gameOpsFakeProvider();
    $this->handler = gameOpsFakeHandler();
    GameOpsConnection::factory()->tmt2()->create();
    $game = Game::factory()->create();
    $this->mode = GameMode::factory()->create(['game_id' => $game->getKey(), 'key' => '5v5']);
    $this->game = $game;
});

/**
 * @param  array<string, mixed>  $attributes
 * @return array{0: MatchSession, 1: Deployment}
 */
function releaseServerSession(object $test, MatchSessionState $state, DeploymentState $deploymentState, array $attributes = []): array
{
    $session = MatchSession::factory()->create([
        'game_id' => $test->game->getKey(),
        'game_mode_id' => $test->mode->getKey(),
        'state' => $state,
        'scheduled_at' => now()->addMinutes(5),
        'sides' => [
            ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Rocket', 'member_user_ids' => [(string) Str::ulid()]],
            ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Aqua', 'member_user_ids' => [(string) Str::ulid()]],
        ],
        ...$attributes,
    ]);
    $deployment = Deployment::factory()->create([
        'match_session_id' => $session->getKey(),
        'provider' => DeploymentProvider::Spawnpoint,
        'attempt' => $session->attempt,
        'lease_id' => 'lease-0123456789abcdef',
        'state' => $deploymentState,
        'host' => '10.99.142.111',
        'port' => 27015,
    ]);

    return [$session, $deployment];
}

it('fails a session that was still setting up with server_lost, and offers retry and a manual server', function (MatchSessionState $state, DeploymentState $deploymentState): void {
    Event::fake([MatchSessionFailed::class]);
    [$session, $deployment] = releaseServerSession($this, $state, $deploymentState);

    $this->actingAs($this->desk)->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/release")
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    $session->refresh();

    expect($deployment->refresh()->state)->toBeIn([DeploymentState::Releasing, DeploymentState::Released])
        ->and($session->state)->toBe(MatchSessionState::Failed)
        ->and($session->failure_reason)->toBe(FailureReason::ServerLost)
        ->and($session->failure_detail)->toBe('Released by the desk.')
        ->and($this->handler->aborted)->toBe([]);

    $affordances = DeskAffordances::for($session, $session->currentDeployment());

    expect($affordances['retry'])->toBeTrue()
        ->and($affordances['manualServer'])->toBeTrue()
        ->and($affordances['release'])->toBeFalse();
    Event::assertDispatched(MatchSessionFailed::class, fn (MatchSessionFailed $event): bool => $event->reason === 'server_lost');
})->with([
    'provisioning' => [MatchSessionState::Provisioning, DeploymentState::Ready],
    'configuring' => [MatchSessionState::Configuring, DeploymentState::InUse],
]);

it('fails a live session and stops its TMT2 match after commit', function (): void {
    Event::fake([MatchSessionFailed::class]);
    [$session, $deployment] = releaseServerSession($this, MatchSessionState::Live, DeploymentState::InUse, [
        'live_at' => now(),
        'handler_match_id' => 'tmt-live-1',
    ]);

    $this->actingAs($this->desk)->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/release", ['confirmed' => true])
        ->assertRedirect();

    $session->refresh();

    expect($session->state)->toBe(MatchSessionState::Failed)
        ->and($session->failure_reason)->toBe(FailureReason::ServerLost)
        ->and($deployment->refresh()->state)->toBeIn([DeploymentState::Releasing, DeploymentState::Released])
        ->and($this->handler->aborted)->toBe(['tmt-live-1']);
    Event::assertDispatched(MatchSessionFailed::class);
});

it('only gives the server back on a failed session', function (): void {
    Event::fake([MatchSessionFailed::class]);
    [$session, $deployment] = releaseServerSession($this, MatchSessionState::Failed, DeploymentState::Ready, [
        'failure_reason' => FailureReason::ConfigureFailed,
        'failure_detail' => 'TMT2 refused the match.',
        'failed_at' => now(),
        'handler_match_id' => 'tmt-failed-1',
    ]);

    $this->actingAs($this->desk)->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/release")
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    $session->refresh();

    expect($deployment->refresh()->state)->toBeIn([DeploymentState::Releasing, DeploymentState::Released])
        ->and($session->state)->toBe(MatchSessionState::Failed)
        ->and($session->failure_reason)->toBe(FailureReason::ConfigureFailed)
        ->and($session->failure_detail)->toBe('TMT2 refused the match.')
        ->and($this->handler->aborted)->toBe([]);
    Event::assertNotDispatched(MatchSessionFailed::class);
});

it('writes the desk note in the desk member\'s language', function (): void {
    [$session] = releaseServerSession($this, MatchSessionState::Provisioning, DeploymentState::Ready);
    app()->setLocale('de');

    gameOpsDispatch(ReleaseServer::class, $session);

    expect($session->refresh()->failure_detail)->toBe('Von der Turnierleitung freigegeben.');
});

it('refuses when the session no longer holds a server', function (): void {
    [$session] = releaseServerSession($this, MatchSessionState::Provisioning, DeploymentState::Released);

    expect(fn () => gameOpsDispatch(ReleaseServer::class, $session))->toThrow(IllegalSessionTransition::class);
    expect($session->refresh()->state)->toBe(MatchSessionState::Provisioning);
});
