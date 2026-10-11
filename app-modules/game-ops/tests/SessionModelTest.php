<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\IllegalSessionTransition;
use Konventix\GameOps\Sessions\SessionTransitions;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
});

it('allows exactly the transitions of the session diagram', function (MatchSessionState $from, MatchSessionState $to, bool $allowed): void {
    expect($from->canTransitionTo($to))->toBe($allowed);
})->with([
    [MatchSessionState::Waiting, MatchSessionState::Provisioning, true],
    [MatchSessionState::Waiting, MatchSessionState::Configuring, true],
    [MatchSessionState::Waiting, MatchSessionState::Failed, true],
    [MatchSessionState::Waiting, MatchSessionState::Cancelled, true],
    [MatchSessionState::Waiting, MatchSessionState::Live, false],
    [MatchSessionState::Provisioning, MatchSessionState::Configuring, true],
    [MatchSessionState::Provisioning, MatchSessionState::Failed, true],
    [MatchSessionState::Provisioning, MatchSessionState::Live, false],
    [MatchSessionState::Configuring, MatchSessionState::Live, true],
    [MatchSessionState::Configuring, MatchSessionState::Provisioning, false],
    [MatchSessionState::Live, MatchSessionState::Ended, true],
    [MatchSessionState::Live, MatchSessionState::Failed, true],
    [MatchSessionState::Live, MatchSessionState::Cancelled, true],
    [MatchSessionState::Live, MatchSessionState::Waiting, false],
    [MatchSessionState::Failed, MatchSessionState::Provisioning, true],
    [MatchSessionState::Failed, MatchSessionState::Configuring, true],
    [MatchSessionState::Failed, MatchSessionState::Waiting, true],
    [MatchSessionState::Failed, MatchSessionState::Ended, false],
    [MatchSessionState::Ended, MatchSessionState::Waiting, false],
    [MatchSessionState::Cancelled, MatchSessionState::Provisioning, false],
    [MatchSessionState::Live, MatchSessionState::Live, false],
]);

it('throws on an illegal move and leaves the state untouched', function (): void {
    $session = MatchSession::factory()->create();

    expect(fn () => SessionTransitions::move($session, MatchSessionState::Live))->toThrow(IllegalSessionTransition::class)
        ->and($session->state)->toBe(MatchSessionState::Waiting);

    SessionTransitions::move($session, MatchSessionState::Provisioning);
    expect($session->state)->toBe(MatchSessionState::Provisioning);
});

it('reopens a terminal session with the next attempt and every per-cycle field cleared', function (MatchSessionState $terminal): void {
    $session = MatchSession::factory()->create([
        'state' => $terminal,
        'attempt' => 2,
        'allocation_failures' => 2,
        'handler_match_id' => 'tmt-9',
        'webhook_token_hash' => str_repeat('a', 64),
        'failure_reason' => FailureReason::HandlerLost,
        'failure_detail' => 'the handler vanished',
        'allow_missing_accounts' => true,
        'handler_misses' => 3,
        'last_handler_seen_at' => now()->subMinutes(2),
        'unhealthy_since' => now()->subMinute(),
        'result' => ['scores' => ['A' => 1, 'B' => 0]],
        'live_at' => now()->subHour(),
        'ended_at' => now(),
        'failed_at' => now()->subMinutes(30),
    ]);

    SessionTransitions::reopen($session);
    $session->save();
    $session->refresh();

    expect($session->state)->toBe(MatchSessionState::Waiting)
        ->and($session->attempt)->toBe(3)
        ->and($session->allocation_failures)->toBe(0)
        ->and($session->handler_match_id)->toBeNull()
        ->and($session->webhook_token_hash)->toBeNull()
        ->and($session->failure_reason)->toBeNull()
        ->and($session->failure_detail)->toBeNull()
        ->and($session->allow_missing_accounts)->toBeFalse()
        ->and($session->handler_misses)->toBe(0)
        ->and($session->last_handler_seen_at)->toBeNull()
        ->and($session->unhealthy_since)->toBeNull()
        ->and($session->result)->toBeNull()
        ->and($session->live_at)->toBeNull()
        ->and($session->ended_at)->toBeNull()
        ->and($session->failed_at)->toBeNull();

    expect(fn () => SessionTransitions::reopen($session))->toThrow(IllegalSessionTransition::class);
})->with([
    'ended' => [MatchSessionState::Ended],
    'cancelled' => [MatchSessionState::Cancelled],
]);

it('checks the catalogue keys at statement end, not at once, so a brand delete may cascade games first', function (): void {
    // Postgres fires a brand's cascades in trigger-name order, which is not
    // creation order. RESTRICT checks the moment the games go and would fail
    // the whole brand delete; NO ACTION checks after the cascades finished.
    $actions = DB::table('pg_constraint')
        ->whereIn('conname', ['game_ops_match_sessions_game_id_foreign', 'game_ops_match_sessions_game_mode_id_foreign'])
        ->pluck('confdeltype', 'conname')
        ->all();

    expect($actions)->toBe([
        'game_ops_match_sessions_game_id_foreign' => 'a',
        'game_ops_match_sessions_game_mode_id_foreign' => 'a',
    ]);
});

it('goes with its brand: deleting the brand removes sessions and deployments despite the catalogue keys', function (): void {
    Queue::fake();
    $session = MatchSession::factory()->create();
    $deployment = Deployment::factory()->create(['match_session_id' => $session->id]);

    $this->brand->delete();

    expect(DB::table('game_ops_deployments')->where('id', $deployment->id)->exists())->toBeFalse()
        ->and(DB::table('game_ops_match_sessions')->where('id', $session->id)->exists())->toBeFalse()
        ->and(DB::table('game_ops_game_modes')->where('id', $session->game_mode_id)->exists())->toBeFalse()
        ->and(DB::table('game_ops_games')->where('id', $session->game_id)->exists())->toBeFalse();
});

it('keeps one session per competition match', function (): void {
    $session = MatchSession::factory()->create();

    expect(fn () => MatchSession::factory()->create(['competition_match_id' => $session->competition_match_id]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('casts state, reason, json and the encrypted manual secrets', function (): void {
    $session = MatchSession::factory()->failed(FailureReason::MissingGameAccounts)->create();
    $deployment = Deployment::factory()->manual()->create(['match_session_id' => $session->id]);

    $session->refresh();
    $deployment->refresh();

    expect($session->failure_reason)->toBe(FailureReason::MissingGameAccounts)
        ->and($session->sides)->toHaveCount(2)
        ->and($session->sides[0])->toHaveKeys(['entrant_id', 'name', 'member_user_ids'])
        ->and($deployment->provider)->toBe(DeploymentProvider::Manual)
        ->and($deployment->manual_secrets)->toBe(['rcon_password' => 'manual-rcon-secret', 'server_password' => 'join'])
        ->and((string) DB::table('game_ops_deployments')->where('id', $deployment->id)->value('manual_secrets'))->not->toContain('manual-rcon-secret');
});

it('answers the newest deployment that still holds or awaits a server as the current one', function (): void {
    $session = MatchSession::factory()->provisioning()->create();
    $old = Deployment::factory()->create(['match_session_id' => $session->id, 'state' => DeploymentState::Failed, 'created_at' => now()->subMinutes(3)]);
    $releasing = Deployment::factory()->create(['match_session_id' => $session->id, 'state' => DeploymentState::Releasing, 'created_at' => now()->subMinutes(2)]);

    expect($session->currentDeployment())->toBeNull();

    $current = Deployment::factory()->create(['match_session_id' => $session->id, 'state' => DeploymentState::Allocating, 'created_at' => now()->subMinute()]);

    expect($session->currentDeployment()?->id)->toBe($current->id)
        ->and(DeploymentState::Allocating->holdsServer())->toBeTrue()
        ->and(DeploymentState::Releasing->holdsServer())->toBeFalse()
        ->and(DeploymentState::Expired->isTerminal())->toBeTrue()
        ->and($old->state->isTerminal())->toBeTrue()
        ->and($releasing->state->isTerminal())->toBeFalse();
});

it('lists the members of every side and tolerates a side without a roster (review S3a L1)', function (): void {
    $session = new MatchSession;
    $session->sides = [
        ['entrant_id' => 'a', 'name' => 'A', 'member_user_ids' => ['u1', 'u2']],
        ['entrant_id' => 'b', 'name' => 'B'],
    ];

    expect($session->memberUserIds())->toBe(['u1', 'u2']);
});
