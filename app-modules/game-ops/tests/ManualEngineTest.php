<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\RecordMatchResult;
use Konventix\Competition\Actions\ScheduleMatch;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\GameOps\Actions\SaveGame;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\ServerProviderResolver;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * The `manual` engine, a game without server control (D-GOP-28, #772): no
 * match handler, no session, no TMT2. Its competitions run with results
 * entered by hand. `cs2` is covered by every other file in this directory.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    Feature::for($this->brand)->activate(app(ModuleGate::class)->featureName('competition'));
});

it('answers "no automatic match" for the manual engine, never an exception or a TMT2 fallback', function (): void {
    expect(GameEngine::Manual->controlsServers())->toBeFalse()
        ->and(GameEngine::Cs2->controlsServers())->toBeTrue();

    // A bare resolver has no driver for it and still does not throw.
    expect((new MatchHandlerResolver(app()))->for(GameEngine::Manual))->toBeNull()
        // The provider's map has TMT2 for cs2 only.
        ->and(app(MatchHandlerResolver::class)->for(GameEngine::Manual))->toBeNull()
        ->and(app(MatchHandlerResolver::class)->for(GameEngine::Cs2))->not->toBeNull();

    // Not even a test override turns a manual game into an automatic one.
    $fake = gameOpsFakeHandler();
    expect(app(MatchHandlerResolver::class)->for(GameEngine::Manual))->toBeNull()
        ->and(app(MatchHandlerResolver::class)->for(GameEngine::Cs2))->toBe($fake);

    $game = Game::factory()->create(['engine' => GameEngine::Manual]);
    $session = MatchSession::factory()->create(['game_id' => $game->id]);
    expect(app(MatchHandlerResolver::class)->forSession($session))->toBeNull();
});

it('opens no session for a match of a manual game and leaves a cs2 game alone', function (): void {
    ['game' => $cs2, 'mode' => $cs2Mode] = gameOpsStage();
    $manual = Game::factory()->create(['engine' => GameEngine::Manual, 'name' => 'Minecraft Varo', 'slug' => 'varo']);
    $mode = GameMode::factory()->create(['game_id' => $manual->id, 'key' => 'varo']);

    event(gameOpsScheduled($this->brand->id, $manual, $mode));
    expect(MatchSession::withoutBrandScope()->count())->toBe(0)
        ->and(Deployment::withoutBrandScope()->count())->toBe(0);

    event(gameOpsScheduled($this->brand->id, $cs2, $cs2Mode));
    expect(MatchSession::withoutBrandScope()->count())->toBe(1);
});

it('plays a competition on a manual game to the end with results entered by hand', function (): void {
    $manual = Game::factory()->create(['engine' => GameEngine::Manual, 'name' => 'Minecraft Varo', 'slug' => 'varo']);
    GameMode::factory()->create(['game_id' => $manual->id, 'key' => 'varo']);

    [$competition] = competitionFieldWithRosters(2);
    Discipline::withoutBrandScope()->whereKey($competition->discipline_id)->update([
        'kind' => 'video_game', 'game_id' => $manual->id, 'game_mode' => 'varo',
    ]);
    $stage = competitionGeneratedStage($competition->refresh());
    Competition::withoutBrandScope()->whereKey($competition->id)->update(['status' => CompetitionStatus::Running]);
    $match = competitionMatchAt($stage, 1, 1);

    // The real schedule path announces the match to GameOps.
    app(ScheduleMatch::class)->handle($match->fresh(), now()->addMinutes(10));

    expect($match->fresh()->announced_at)->not->toBeNull()
        ->and(MatchSession::withoutBrandScope()->count())->toBe(0);

    $sides = competitionSidesOf($match);
    Event::fake([MatchFinished::class]);

    $finished = app(RecordMatchResult::class)->handle($match->fresh(), [$sides[1] => 2, $sides[2] => 1], $sides[1]);

    expect($finished->state)->toBe(MatchState::Finished)
        ->and($finished->winner_entrant_id)->toBe($sides[1])
        ->and(MatchSession::withoutBrandScope()->count())->toBe(0);
    Event::assertDispatched(MatchFinished::class);
});

it('fails a session that somehow holds a manual game instead of configuring it', function (): void {
    $manual = Game::factory()->create(['engine' => GameEngine::Manual]);
    $session = MatchSession::factory()->create(['game_id' => $manual->id, 'state' => MatchSessionState::Configuring]);
    Deployment::factory()->create(['match_session_id' => $session->id, 'state' => 'ready']);

    (new ConfigureMatch($session->id))->handle(app(ActionDispatcher::class), app(ServerProviderResolver::class), app(MatchHandlerResolver::class));

    expect($session->fresh()->state)->toBe(MatchSessionState::Failed)
        ->and($session->fresh()->failure_detail)->toContain('no server control');
});

it('refuses to switch a game to manual while a session is open and allows it once they are over', function (): void {
    $system = app(ActionDispatcher::class)->as(Actor::system('game-ops:test'));
    $game = $system->dispatch(SaveGame::class, (string) $this->brand->getKey(), gameOpsGameInput());
    $session = MatchSession::factory()->create([
        'game_id' => $game->id,
        'game_mode_id' => GameMode::withoutBrandScope()->where('game_id', $game->id)->where('key', 'competitive')->value('id'),
        'state' => MatchSessionState::Waiting,
    ]);
    $modes = GameMode::withoutBrandScope()->where('game_id', $game->id)->get()->map(static fn (GameMode $mode): array => [
        'id' => (string) $mode->getKey(), 'key' => $mode->key, 'name' => $mode->name, 'teamSize' => $mode->team_size,
        'spawnpointTemplate' => $mode->spawnpoint_template, 'ttlSeconds' => $mode->ttl_seconds, 'leadMinutes' => $mode->lead_minutes,
    ])->all();
    $switch = fn (): Game => $system->dispatch(SaveGame::class, (string) $this->brand->getKey(), gameOpsGameInput(['engine' => 'manual'], $modes), $game);

    expect($switch)->toThrow(ValidationException::class, 'open match sessions');
    expect($game->fresh()->engine)->toBe(GameEngine::Cs2);

    $session->forceFill(['state' => MatchSessionState::Cancelled])->save();

    $switch();
    expect($game->fresh()->engine)->toBe(GameEngine::Manual);
});
