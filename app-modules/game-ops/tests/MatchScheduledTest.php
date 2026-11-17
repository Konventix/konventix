<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\GameOps\Actions\UpsertMatchSession;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\SessionSnapshot;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    ['game' => $this->game, 'mode' => $this->mode] = gameOpsStage();
    Event::fake([MatchSessionFailed::class]);
});

it('opens a waiting session from MatchScheduled with the sides, maps and best-of it announced', function (): void {
    $event = gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['bestOf' => 3]);

    event($event);

    $session = MatchSession::withoutBrandScope()->where('competition_match_id', $event->matchId)->sole();

    expect($session->state)->toBe(MatchSessionState::Waiting)
        ->and($session->brand_id)->toBe($this->brand->id)
        ->and($session->game_mode_id)->toBe($this->mode->id)
        ->and($session->best_of)->toBe(3)
        ->and($session->map_pool)->toBe($event->mapPool)
        ->and($session->scheduled_at->equalTo(CarbonImmutable::parse($event->scheduledAt)))->toBeTrue()
        ->and($session->sides)->toBe([
            ['entrant_id' => $event->entrantIds[0], 'name' => 'Team Alpha', 'member_user_ids' => $event->memberUserIds[$event->entrantIds[0]]],
            ['entrant_id' => $event->entrantIds[1], 'name' => 'Team Beta', 'member_user_ids' => $event->memberUserIds[$event->entrantIds[1]]],
        ]);
});

it('does nothing while the module is off for the event brand', function (): void {
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));

    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode));

    expect(MatchSession::withoutBrandScope()->count())->toBe(0);
});

it('ignores a match with no game, an unknown mode or a retired game', function (): void {
    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['gameId' => null, 'gameMode' => null]));
    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['gameMode' => 'wingman']));

    $this->game->forceFill(['is_active' => false])->save();
    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode));

    expect(MatchSession::withoutBrandScope()->count())->toBe(0);
});

it('moves a waiting session when its match is rescheduled', function (): void {
    $event = gameOpsScheduled($this->brand->id, $this->game, $this->mode);
    event($event);

    $later = now()->addHours(3)->startOfMinute();
    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, [
        'matchId' => $event->matchId,
        'scheduledAt' => $later->toIso8601String(),
        'entrantIds' => $event->entrantIds,
        'memberUserIds' => $event->memberUserIds,
        'entrantNames' => $event->entrantNames,
    ]));

    $session = MatchSession::withoutBrandScope()->sole();
    expect($session->scheduled_at->equalTo($later))->toBeTrue()
        ->and($session->state)->toBe(MatchSessionState::Waiting);
});

it('records new sides on a running session without touching its server', function (): void {
    $event = gameOpsScheduled($this->brand->id, $this->game, $this->mode);
    event($event);
    $session = MatchSession::withoutBrandScope()->sole();
    $session->forceFill(['state' => MatchSessionState::Provisioning])->save();
    Deployment::factory()->create(['match_session_id' => $session->id]);

    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, [
        'matchId' => $event->matchId,
        'entrantIds' => $event->entrantIds,
        'memberUserIds' => $event->memberUserIds,
        'entrantNames' => [$event->entrantIds[0] => 'Team Alpha Renamed', $event->entrantIds[1] => 'Team Beta'],
    ]));

    $session->refresh();
    expect($session->state)->toBe(MatchSessionState::Provisioning)
        ->and($session->sides[0]['name'])->toBe('Team Alpha Renamed')
        ->and(Deployment::withoutBrandScope()->count())->toBe(1)
        ->and(Deployment::withoutBrandScope()->sole()->state)->toBe(DeploymentState::Allocating);
});

it('keeps exactly one session when the same MatchScheduled arrives twice or races an insert', function (): void {
    $event = gameOpsScheduled($this->brand->id, $this->game, $this->mode);

    event($event);
    event($event);

    expect(MatchSession::withoutBrandScope()->count())->toBe(1);

    // The other worker's row lands between our read and our insert: the
    // insert is ON CONFLICT DO NOTHING, never a unique-violation 500.
    $racing = gameOpsScheduled($this->brand->id, $this->game, $this->mode);
    MatchSession::factory()->create([
        'competition_match_id' => $racing->matchId,
        'game_id' => $this->game->id,
        'game_mode_id' => $this->mode->id,
    ]);

    $session = gameOpsDispatch(UpsertMatchSession::class, SessionSnapshot::ofMatchScheduled($racing));

    expect($session)->toBeInstanceOf(MatchSession::class)
        ->and(MatchSession::withoutBrandScope()->where('competition_match_id', $racing->matchId)->count())->toBe(1);
});

it('reopens a cancelled session for a replay with the next attempt', function (): void {
    $event = gameOpsScheduled($this->brand->id, $this->game, $this->mode);
    event($event);
    $session = MatchSession::withoutBrandScope()->sole();
    $session->forceFill(['state' => MatchSessionState::Cancelled])->save();

    event($event);

    $session->refresh();
    expect($session->state)->toBe(MatchSessionState::Waiting)
        ->and($session->attempt)->toBe(2);
});

it('fails a session at once when the map pool cannot carry the best-of, and recovers when the pool is fixed', function (): void {
    $event = gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['bestOf' => 3, 'mapPool' => ['de_mirage', 'de_nuke']]);

    event($event);

    $session = MatchSession::withoutBrandScope()->sole();
    expect($session->state)->toBe(MatchSessionState::Failed)
        ->and($session->failure_reason)->toBe(FailureReason::ConfigureFailed)
        ->and($session->failure_detail)->toContain('best of 3');
    Event::assertDispatched(MatchSessionFailed::class, fn (MatchSessionFailed $failed): bool => $failed->reason === 'configure_failed'
        && $failed->competitionMatchId === $event->matchId);

    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, [
        'matchId' => $event->matchId,
        'bestOf' => 3,
        'mapPool' => ['de_mirage', 'de_nuke', 'de_inferno'],
    ]));

    $session->refresh();
    expect($session->state)->toBe(MatchSessionState::Waiting)
        ->and($session->failure_reason)->toBeNull();
});

it('fails a session that has no map pool at all', function (): void {
    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['mapPool' => []]));

    expect(MatchSession::withoutBrandScope()->sole()->failure_detail)->toBe('The discipline has no map pool.');
});

it('refuses a console user without the capability', function (): void {
    $this->actingAs(User::factory()->create());
    $snapshot = SessionSnapshot::ofMatchScheduled(gameOpsScheduled($this->brand->id, $this->game, $this->mode));

    expect(fn () => app(ActionDispatcher::class)->dispatch(UpsertMatchSession::class, $snapshot))
        ->toThrow(AuthorizationDenied::class);
    expect(MatchSession::withoutBrandScope()->count())->toBe(0);
});

it('builds no snapshot for a match that is not a video game', function (): void {
    expect(SessionSnapshot::ofMatchScheduled(gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['gameId' => null])))->toBeNull()
        ->and(SessionSnapshot::ofMatchScheduled(gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['gameMode' => null])))->toBeNull();
});

it('ignores a match whose game id belongs to another brand', function (): void {
    $other = Brand::factory()->create(['operator_id' => $this->brand->operator_id, 'slug' => 'gameops-upsert-other']);
    $foreign = Game::factory()->create(['brand_id' => $other->id, 'engine' => GameEngine::Cs2, 'is_active' => true]);
    GameMode::factory()->create(['brand_id' => $other->id, 'game_id' => $foreign->id, 'key' => '5v5']);

    event(gameOpsScheduled($this->brand->id, $foreign, $this->mode));

    expect(MatchSession::withoutBrandScope()->count())->toBe(0);
});

it('keeps the sporting snapshot of a live session while its sides change', function (): void {
    $event = gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['bestOf' => 3]);
    event($event);
    $session = MatchSession::withoutBrandScope()->sole();
    $session->forceFill(['state' => MatchSessionState::Live])->save();
    $scheduledAt = $session->refresh()->scheduled_at;

    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, [
        'matchId' => $event->matchId,
        'bestOf' => 1,
        'mapPool' => ['de_mirage'],
        'scheduledAt' => now()->addDays(2)->toIso8601String(),
        'entrantIds' => $event->entrantIds,
        'memberUserIds' => $event->memberUserIds,
        'entrantNames' => [$event->entrantIds[0] => 'Renamed', $event->entrantIds[1] => 'Team Beta'],
    ]));

    $session->refresh();
    expect($session->state)->toBe(MatchSessionState::Live)
        ->and($session->best_of)->toBe(3)
        ->and($session->map_pool)->toBe($event->mapPool)
        ->and($session->scheduled_at->equalTo($scheduledAt))->toBeTrue()
        ->and($session->sides[0]['name'])->toBe('Renamed');
});

it('takes a new best-of and map pool on a provisioning or failed session', function (MatchSessionState $state): void {
    $event = gameOpsScheduled($this->brand->id, $this->game, $this->mode);
    event($event);
    $session = MatchSession::withoutBrandScope()->sole();
    $session->forceFill(['state' => $state])->save();

    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, [
        'matchId' => $event->matchId,
        'bestOf' => 3,
        'mapPool' => ['de_mirage', 'de_nuke', 'de_inferno'],
    ]));

    $session->refresh();
    expect($session->state)->toBe($state)
        ->and($session->best_of)->toBe(3)
        ->and($session->map_pool)->toBe(['de_mirage', 'de_nuke', 'de_inferno']);
})->with([MatchSessionState::Provisioning, MatchSessionState::Failed]);

it('does not resurrect a configure failure that once held a server', function (): void {
    $event = gameOpsScheduled($this->brand->id, $this->game, $this->mode);
    event($event);
    $session = MatchSession::withoutBrandScope()->sole();
    $session->forceFill([
        'state' => MatchSessionState::Failed,
        'failure_reason' => FailureReason::ConfigureFailed,
        'failed_at' => now(),
    ])->save();
    Deployment::factory()->create(['match_session_id' => $session->id, 'state' => DeploymentState::Released]);

    event($event);

    $session->refresh();
    expect($session->state)->toBe(MatchSessionState::Failed)
        ->and($session->failure_reason)->toBe(FailureReason::ConfigureFailed);
});

it('fails a session at once when the match does not have exactly two sides, and recovers when it does (#424)', function (): void {
    $solo = (string) Str::ulid();
    $event = gameOpsScheduled($this->brand->id, $this->game, $this->mode, [
        'entrantIds' => [$solo],
        'memberUserIds' => [$solo => [(string) Str::ulid()]],
        'entrantNames' => [$solo => 'Team Alpha'],
    ]);

    expect(GameEngine::Cs2->definition()->problemsWith(SessionSnapshot::ofMatchScheduled($event)))->toBe('A match needs exactly two sides; this one has 1.');

    event($event);

    $session = MatchSession::withoutBrandScope()->sole();
    expect($session->state)->toBe(MatchSessionState::Failed)
        ->and($session->failure_reason)->toBe(FailureReason::ConfigureFailed)
        ->and($session->failure_detail)->toBe('A match needs exactly two sides; this one has 1.');
    Event::assertDispatched(MatchSessionFailed::class, fn (MatchSessionFailed $failed): bool => $failed->reason === 'configure_failed'
        && $failed->competitionMatchId === $event->matchId);

    // Announced again with both sides: back to waiting, like a fixed pool.
    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['matchId' => $event->matchId]));

    $session->refresh();
    expect($session->state)->toBe(MatchSessionState::Waiting)
        ->and($session->failure_reason)->toBeNull()
        ->and(GameEngine::Cs2->definition()->problemsWith(SessionSnapshot::ofMatchScheduled(gameOpsScheduled($this->brand->id, $this->game, $this->mode))))->toBeNull();
});

it('refreshes the failure detail when a session that failed at announce time is announced again with a different problem (#424)', function (): void {
    $short = gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['bestOf' => 3, 'mapPool' => ['de_mirage', 'de_nuke']]);

    event($short);

    $session = MatchSession::withoutBrandScope()->sole();
    $poolDetail = $session->failure_detail;
    expect($session->state)->toBe(MatchSessionState::Failed);

    $solo = (string) Str::ulid();
    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, [
        'matchId' => $short->matchId,
        'entrantIds' => [$solo],
        'memberUserIds' => [$solo => [(string) Str::ulid()]],
        'entrantNames' => [$solo => 'Team Alpha'],
    ]));

    $session->refresh();
    expect($session->state)->toBe(MatchSessionState::Failed)
        ->and($session->failure_reason)->toBe(FailureReason::ConfigureFailed)
        ->and($session->failure_detail)->toBe('A match needs exactly two sides; this one has 1.')
        ->and($session->failure_detail)->not->toBe($poolDetail);
});
