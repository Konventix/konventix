<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Enums\MapRule;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Matches\EngineDefinition;
use Konventix\GameOps\Matches\MatchHandler;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Matches\Tmt2\Tmt2MatchHandler;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\ServerProviderResolver;
use Konventix\GameOps\Sessions\SessionSnapshot;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The engine as a definition, not a label (A1, #779): one place per engine
 * for the handler, the server kind, the account provider and the rules, and
 * the console's name for it (D-GOP-36).
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
});

/**
 * @param  list<string>  $mapPool
 * @param  int  $sides  how many sides the match has
 */
function engineDefinitionSnapshot(array $mapPool, int $bestOf, int $sides = 2): SessionSnapshot
{
    $list = [];

    for ($i = 0; $i < $sides; $i++) {
        $list[] = ['entrant_id' => (string) Str::ulid(), 'name' => 'Team '.$i, 'member_user_ids' => []];
    }

    return new SessionSnapshot(
        competitionMatchId: (string) Str::ulid(),
        competitionId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: (string) Str::ulid(),
        gameId: (string) Str::ulid(),
        gameMode: 'competitive',
        scheduledAt: CarbonImmutable::now(),
        bestOf: $bestOf,
        mapPool: $mapPool,
        sides: $list,
    );
}

it('gives every engine a definition, cs2 with TMT2, CS2 servers, Steam and the veto rules', function (): void {
    foreach (GameEngine::cases() as $engine) {
        expect($engine->definition())->toBeInstanceOf(EngineDefinition::class);
    }

    $cs2 = GameEngine::Cs2->definition();

    expect($cs2->handler)->toBe(Tmt2MatchHandler::class)
        ->and(is_subclass_of($cs2->handler, MatchHandler::class))->toBeTrue()
        ->and($cs2->serverKind)->toBe(ServerKind::Cs2)
        ->and($cs2->accountProvider)->toBe('steam')
        ->and($cs2->sides)->toBe(2)
        ->and($cs2->mapRule)->toBe(MapRule::PoolAtLeastBestOf)
        ->and($cs2->resultUnit)->toBe('maps')
        ->and($cs2->controlsServers())->toBeTrue();
});

it('defines manual as nothing: no handler, no server kind, no account, no rules (D-GOP-28)', function (): void {
    expect(GameEngine::Manual->definition())->toEqual(EngineDefinition::none());

    $manual = GameEngine::Manual->definition();

    expect($manual->handler)->toBeNull()
        ->and($manual->serverKind)->toBeNull()
        ->and($manual->accountProvider)->toBeNull()
        ->and($manual->sides)->toBeNull()
        ->and($manual->mapRule)->toBe(MapRule::None)
        ->and($manual->resultUnit)->toBeNull()
        ->and($manual->controlsServers())->toBeFalse()
        // Whatever the match looks like, a manual engine finds nothing wrong with it.
        ->and($manual->problemsWith(engineDefinitionSnapshot([], 5, 7)))->toBeNull();
});

it('lets the engine answer whether it controls servers from its definition', function (): void {
    foreach (GameEngine::cases() as $engine) {
        expect($engine->controlsServers())->toBe($engine->definition()->handler !== null);
    }

    expect(GameEngine::Cs2->controlsServers())->toBeTrue()
        ->and(GameEngine::Manual->controlsServers())->toBeFalse();
});

it('keeps the cs2 announce-time rules and their texts as they were, the sides before the pool', function (): void {
    $cs2 = GameEngine::Cs2->definition();

    expect($cs2->problemsWith(engineDefinitionSnapshot(['de_mirage'], 1)))->toBeNull()
        ->and($cs2->problemsWith(engineDefinitionSnapshot(['de_mirage', 'de_nuke', 'de_inferno'], 3)))->toBeNull()
        ->and($cs2->problemsWith(engineDefinitionSnapshot([], 1)))->toBe('The discipline has no map pool.')
        ->and($cs2->problemsWith(engineDefinitionSnapshot(['de_mirage', 'de_nuke'], 3)))->toBe('The map pool has 2 maps, fewer than best of 3 needs.')
        ->and($cs2->problemsWith(engineDefinitionSnapshot(['de_mirage'], 1, 1)))->toBe('A match needs exactly two sides; this one has 1.')
        ->and($cs2->problemsWith(engineDefinitionSnapshot(['de_mirage'], 1, 3)))->toBe('A match needs exactly two sides; this one has 3.')
        // Both wrong: the sides are named first, as before.
        ->and($cs2->problemsWith(engineDefinitionSnapshot([], 3, 1)))->toBe('A match needs exactly two sides; this one has 1.');

    expect(MapRule::None->problem([], 3))->toBeNull()
        ->and(MapRule::PoolAtLeastBestOf->problem(['a', 'b', 'c'], 3))->toBeNull();
});

it('asks the same rules of a stored session before configuring it', function (): void {
    $cs2 = GameEngine::Cs2->definition();
    $session = MatchSession::factory()->make(['best_of' => 3, 'map_pool' => ['de_mirage', 'de_nuke']]);

    expect($cs2->problemsWithSession($session))->toBe('The map pool has 2 maps, fewer than best of 3 needs.');

    $session->map_pool = ['de_mirage', 'de_nuke', 'de_inferno'];
    expect($cs2->problemsWithSession($session))->toBeNull();

    $session->sides = [$session->sides[0]];
    expect($cs2->problemsWithSession($session))->toBe('A match needs exactly two sides; this one has 1.');
});

it('fails a configuring cs2 session on the engine rules without calling the handler', function (): void {
    $handler = gameOpsFakeHandler();
    ['game' => $game, 'mode' => $mode] = gameOpsStage();
    $session = MatchSession::factory()->create([
        'game_id' => $game->id,
        'game_mode_id' => $mode->id,
        'state' => MatchSessionState::Configuring,
        'best_of' => 3,
        'map_pool' => ['de_mirage'],
    ]);
    Deployment::factory()->ready()->create(['match_session_id' => $session->id]);

    (new ConfigureMatch($session->id))->handle(app(ActionDispatcher::class), app(ServerProviderResolver::class), app(MatchHandlerResolver::class));

    expect($session->fresh()->state)->toBe(MatchSessionState::Failed)
        ->and($session->fresh()->failure_detail)->toBe('The map pool has 1 maps, fewer than best of 3 needs.')
        ->and($handler->configured)->toBe([]);
});

it('publishes what a mode offers as scalars from the definition', function (): void {
    $mode = new GameMode;

    expect(GameEngine::Cs2->definition()->capabilities($mode))->toBe([
        'automated' => true,
        'reportsResults' => true,
        'maps' => 'pool_at_least_best_of',
        'sides' => 2,
        'requiredAccount' => 'steam',
        'joinScheme' => 'steam_connect',
    ])->and(GameEngine::Manual->definition()->capabilities($mode))->toBe([
        'automated' => false,
        'reportsResults' => false,
        'maps' => 'none',
        'sides' => null,
        'requiredAccount' => null,
        'joinScheme' => null,
    ]);
});

it('resolves every engine\'s handler from its definition, with no map of its own', function (): void {
    $bare = new MatchHandlerResolver(app());

    foreach (GameEngine::cases() as $engine) {
        $class = $engine->definition()->handler;

        expect($class === null ? $bare->for($engine) : get_class($bare->for($engine) ?? new stdClass))->toBe($class);
    }

    $manual = Game::factory()->create(['engine' => GameEngine::Manual]);
    $session = MatchSession::factory()->create(['game_id' => $manual->id]);

    expect($bare->engineOf($session))->toBe(GameEngine::Manual)
        ->and($bare->forSession($session))->toBeNull();
});

it('names the engines for the console, manual as played by hand in both languages (D-GOP-36)', function (): void {
    expect(GameEngine::Cs2->label())->toBe('CS2')
        ->and(GameEngine::Manual->label())->toBe('Played by hand, no server')
        // The stored value does not change with the name.
        ->and(GameEngine::Manual->value)->toBe('manual');

    app()->setLocale('de');

    expect(GameEngine::Cs2->label())->toBe('CS2')
        ->and(GameEngine::Manual->label())->toBe('Ohne Server, von Hand gespielt');
});
