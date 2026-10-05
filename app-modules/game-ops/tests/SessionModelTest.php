<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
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

it('reopens only a terminal session, with the next attempt and a clean slate', function (): void {
    $session = MatchSession::factory()->create([
        'state' => MatchSessionState::Ended,
        'attempt' => 2,
        'handler_match_id' => 'tmt-9',
        'webhook_token_hash' => str_repeat('a', 64),
        'result' => ['scores' => ['A' => 1, 'B' => 0]],
        'allow_missing_accounts' => true,
        'live_at' => now(),
        'ended_at' => now(),
    ]);

    SessionTransitions::reopen($session);
    $session->save();
    $session->refresh();

    expect($session->state)->toBe(MatchSessionState::Waiting)
        ->and($session->attempt)->toBe(3)
        ->and($session->handler_match_id)->toBeNull()
        ->and($session->webhook_token_hash)->toBeNull()
        ->and($session->result)->toBeNull()
        ->and($session->allow_missing_accounts)->toBeFalse()
        ->and($session->live_at)->toBeNull()
        ->and($session->ended_at)->toBeNull();

    expect(fn () => SessionTransitions::reopen($session))->toThrow(IllegalSessionTransition::class);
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
