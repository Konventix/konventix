<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Konventix\GameOps\Actions\RetireGame;
use Konventix\GameOps\Actions\RetractMatchSession;
use Konventix\GameOps\Actions\SaveGame;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Events\MatchSessionClosed;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * C1 (#784, CONTRACT-02, MODEL-10): a re-announcement without a usable game
 * retracts the open session, and the catalogue cannot pull the game or its
 * engine from under an open session.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    ['game' => $this->game, 'mode' => $this->mode] = gameOpsStage();
    $this->provider = gameOpsFakeProvider();
    Event::fake([MatchSessionClosed::class, MatchSessionFailed::class, GameOpsActionRecorded::class]);
    $this->scheduled = gameOpsScheduled($this->brand->id, $this->game, $this->mode);
    event($this->scheduled);
    $this->session = MatchSession::withoutBrandScope()->sole();
});

dataset('unusable announcements', [
    'game retired' => ['retired', [], RetractMatchSession::GAME_UNUSABLE],
    'mode gone' => ['none', ['gameMode' => 'no-such-mode'], RetractMatchSession::MODE_GONE],
    'played by hand now' => ['manual', [], RetractMatchSession::PLAYED_BY_HAND],
    'no game any more' => ['none', ['gameId' => null, 'gameMode' => null], RetractMatchSession::NO_GAME],
]);

it('retracts an open session when the match is announced again without a usable game, and gives its server back', function (string $change, array $overrides, string $reason): void {
    $this->session->forceFill(['state' => MatchSessionState::Configuring])->save();
    $deployment = Deployment::factory()->ready()->create(['match_session_id' => $this->session->id]);

    match ($change) {
        'retired' => Game::withoutBrandScope()->whereKey($this->game->id)->update(['is_active' => false]),
        'manual' => Game::withoutBrandScope()->whereKey($this->game->id)->update(['engine' => GameEngine::Manual->value]),
        default => null,
    };

    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['matchId' => $this->scheduled->matchId, ...$overrides]));

    $this->session->refresh();
    expect($this->session->state)->toBe(MatchSessionState::Cancelled)
        ->and($this->session->failure_detail)->toBe($reason)
        ->and($deployment->fresh()->state->holdsServer())->toBeFalse()
        ->and($this->provider->released)->toBe([$deployment->lease_id]);
    Event::assertDispatched(MatchSessionClosed::class, fn (MatchSessionClosed $closed): bool => $closed->reason === MatchSessionClosed::ABANDONED
        && $closed->competitionMatchId === $this->scheduled->matchId);
    Event::assertDispatched(GameOpsActionRecorded::class, fn (GameOpsActionRecorded $recorded): bool => $recorded->action === 'game-ops.session-retracted'
        && $recorded->context['reason'] === $reason && $recorded->context['engine'] === 'cs2');
})->with('unusable announcements');

it('leaves a finished session alone and opens it again once the match has a usable game', function (): void {
    $this->session->forceFill(['state' => MatchSessionState::Ended])->save();
    Game::withoutBrandScope()->whereKey($this->game->id)->update(['is_active' => false]);

    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['matchId' => $this->scheduled->matchId]));
    expect($this->session->fresh()->state)->toBe(MatchSessionState::Ended);
    Event::assertNotDispatched(GameOpsActionRecorded::class, fn (GameOpsActionRecorded $recorded): bool => $recorded->action === 'game-ops.session-retracted');

    // A retracted session comes back on the next usable announcement.
    Game::withoutBrandScope()->whereKey($this->game->id)->update(['is_active' => true]);
    $this->session->forceFill(['state' => MatchSessionState::Waiting])->save();
    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['matchId' => $this->scheduled->matchId, 'gameId' => null, 'gameMode' => null]));
    expect($this->session->fresh()->state)->toBe(MatchSessionState::Cancelled);

    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['matchId' => $this->scheduled->matchId]));
    expect($this->session->fresh()->state)->toBe(MatchSessionState::Waiting)
        ->and($this->session->fresh()->attempt)->toBe(2);
});

it('does nothing for an unusable announcement of a match without a session', function (): void {
    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['gameId' => null, 'gameMode' => null]));

    expect(MatchSession::withoutBrandScope()->count())->toBe(1)
        ->and($this->session->fresh()->state)->toBe(MatchSessionState::Waiting);
});

it('refuses to retire a game with open sessions and retires it once they are over', function (): void {
    $system = app(ActionDispatcher::class)->as(Actor::system('game-ops:test'));

    expect(fn () => $system->dispatch(RetireGame::class, $this->game->fresh()))->toThrow(ValidationException::class, 'open match sessions');
    expect($this->game->fresh()->is_active)->toBeTrue();

    $this->session->forceFill(['state' => MatchSessionState::Cancelled])->save();
    $system->dispatch(RetireGame::class, $this->game->fresh());

    expect($this->game->fresh()->is_active)->toBeFalse();
});

it('refuses an engine change in either direction while a session is open, and audits the engine', function (): void {
    $system = app(ActionDispatcher::class)->as(Actor::system('game-ops:test'));
    $game = $system->dispatch(SaveGame::class, (string) $this->brand->getKey(), gameOpsGameInput(['engine' => 'manual', 'slug' => 'varo']));
    $mode = GameMode::withoutBrandScope()->where('game_id', $game->id)->where('key', 'competitive')->sole();
    $open = MatchSession::factory()->create(['game_id' => $game->id, 'game_mode_id' => $mode->id, 'state' => MatchSessionState::Waiting]);
    $modes = GameMode::withoutBrandScope()->where('game_id', $game->id)->get()->map(static fn (GameMode $mode): array => [
        'id' => (string) $mode->getKey(), 'key' => $mode->key, 'name' => $mode->name, 'teamSize' => $mode->team_size,
        'spawnpointTemplate' => $mode->spawnpoint_template, 'ttlSeconds' => $mode->ttl_seconds, 'leadMinutes' => $mode->lead_minutes,
    ])->all();
    $toCs2 = fn (): Game => $system->dispatch(SaveGame::class, (string) $this->brand->getKey(), gameOpsGameInput(['engine' => 'cs2', 'slug' => 'varo'], $modes), $game->fresh());

    // manual → cs2 with an open session: its matches would start leasing mid-event.
    expect($toCs2)->toThrow(ValidationException::class, 'open match sessions');
    expect($game->fresh()->engine)->toBe(GameEngine::Manual);

    $open->forceFill(['state' => MatchSessionState::Cancelled])->save();
    $toCs2();

    expect($game->fresh()->engine)->toBe(GameEngine::Cs2);
    Event::assertDispatched(GameOpsActionRecorded::class, fn (GameOpsActionRecorded $recorded): bool => $recorded->action === 'game-ops.game-created'
        && $recorded->context['engine'] === 'manual');
    Event::assertDispatched(GameOpsActionRecorded::class, fn (GameOpsActionRecorded $recorded): bool => $recorded->action === 'game-ops.game-updated'
        && $recorded->context['engine'] === 'cs2' && $recorded->context['engine_before'] === 'manual');
});
