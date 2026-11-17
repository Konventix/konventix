<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;

/**
 * A session keeps the engine it was set up for (A3, #781, MODEL-10): its
 * handler comes from the session, not from the game's current engine.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    ['game' => $this->game, 'mode' => $this->mode] = gameOpsStage();
    Event::fake([MatchSessionLive::class, MatchSessionFailed::class]);
});

it('pins the game\'s engine on a new session', function (): void {
    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode));

    expect(MatchSession::withoutBrandScope()->sole()->engine)->toBe(GameEngine::Cs2);
});

it('keeps an open session on its engine when the game\'s engine changes, and configures it with that handler', function (): void {
    gameOpsFakeProvider();
    $handler = gameOpsFakeHandler();
    $scheduled = gameOpsScheduled($this->brand->id, $this->game, $this->mode);
    event($scheduled);
    $session = MatchSession::withoutBrandScope()->sole();
    gameOpsLinkRosters($session);

    // Past every guard: the game's row says manual now.
    Game::withoutBrandScope()->whereKey($this->game->id)->update(['engine' => GameEngine::Manual->value]);

    $session->refresh();
    expect($session->engine)->toBe(GameEngine::Cs2)
        ->and(app(MatchHandlerResolver::class)->engineOf($session))->toBe(GameEngine::Cs2)
        ->and(app(MatchHandlerResolver::class)->forSession($session))->toBe($handler);

    $session->forceFill(['state' => MatchSessionState::Configuring])->save();
    Deployment::factory()->ready()->create(['match_session_id' => $session->id]);

    ConfigureMatch::dispatch($session->id);

    expect($handler->configured)->toHaveCount(1)
        ->and($session->fresh()->state)->toBe(MatchSessionState::Live);
});

it('takes the game\'s engine again when a finished session is reopened or the match moves to another game', function (): void {
    $scheduled = gameOpsScheduled($this->brand->id, $this->game, $this->mode);
    event($scheduled);
    $session = MatchSession::withoutBrandScope()->sole();

    // A session that ended on another engine starts its next attempt on the game's.
    $session->forceFill(['engine' => GameEngine::Manual, 'state' => MatchSessionState::Cancelled])->save();
    event(gameOpsScheduled($this->brand->id, $this->game, $this->mode, ['matchId' => $scheduled->matchId]));

    expect($session->fresh()->state)->toBe(MatchSessionState::Waiting)
        ->and($session->fresh()->engine)->toBe(GameEngine::Cs2)
        ->and($session->fresh()->attempt)->toBe(2);

    // A waiting session moved to another game takes that game's engine.
    $session->forceFill(['engine' => GameEngine::Manual])->save();
    $other = Game::factory()->create(['engine' => GameEngine::Cs2, 'is_active' => true]);
    $otherMode = GameMode::factory()->create(['game_id' => $other->id, 'key' => '5v5']);
    event(gameOpsScheduled($this->brand->id, $other, $otherMode, ['matchId' => $scheduled->matchId]));

    expect($session->fresh()->game_id)->toBe($other->id)
        ->and($session->fresh()->engine)->toBe(GameEngine::Cs2);
});

it('backfills the engine of existing sessions from their game and is reversible', function (): void {
    $migration = require __DIR__.'/../database/migrations/2026_11_17_100000_add_engine_to_game_ops_match_sessions.php';
    $cs2 = MatchSession::factory()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id]);
    $manualGame = Game::factory()->create(['engine' => GameEngine::Manual]);
    $manual = MatchSession::factory()->create(['game_id' => $manualGame->id, 'state' => MatchSessionState::Cancelled]);

    $migration->down();
    expect(DB::getSchemaBuilder()->hasColumn('game_ops_match_sessions', 'engine'))->toBeFalse();

    $migration->up();

    expect($cs2->fresh()->engine)->toBe(GameEngine::Cs2)
        ->and($manual->fresh()->engine)->toBe(GameEngine::Manual);

    // A row written without the column (code from before it) reads as cs2,
    // the only engine that opened sessions then.
    $id = (string) Str::ulid();
    DB::table('game_ops_match_sessions')->insert([
        'id' => $id, 'brand_id' => $this->brand->id, 'competition_match_id' => (string) Str::ulid(),
        'competition_id' => (string) Str::ulid(), 'event_id' => (string) Str::ulid(),
        'game_id' => $this->game->id, 'game_mode_id' => $this->mode->id, 'state' => 'waiting',
        'scheduled_at' => now(), 'map_pool' => '[]', 'sides' => '[]', 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(DB::table('game_ops_match_sessions')->where('id', $id)->value('engine'))->toBe('cs2');
});
