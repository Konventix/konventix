<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Models\GameCatalogueEntry;
use Konventix\GameOps\Actions\AnnounceCatalogue;
use Konventix\GameOps\Actions\RetireGame;
use Konventix\GameOps\Actions\SaveGame;
use Konventix\GameOps\Data\GameInput;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Events\GameCatalogued;
use Konventix\GameOps\Events\GameRetired;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;

/**
 * The game catalogue (design §4.1): a brand's titles and modes, saved only
 * through the dispatcher (D-GOP-15), each save announced to Competition as
 * `GameCatalogued` (ADR-0062's payload — identity and modes, nothing else).
 */
function gameCatalogueSystem(): ActionDispatcher
{
    return app(ActionDispatcher::class)->as(Actor::system('game-ops:test'));
}

/**
 * What a CS2 mode publishes (A2, #780): the contract Competition reads
 * instead of the engine string.
 *
 * @return array<string, mixed>
 */
function gameCatalogueCs2Capabilities(): array
{
    return ['automated' => true, 'reportsResults' => true, 'maps' => 'pool_at_least_best_of', 'sides' => 2, 'requiredAccount' => 'steam', 'joinScheme' => 'steam_connect'];
}

it('saves a game with its modes and announces it with ADR-0062\'s payload', function (): void {
    $brand = $this->withBrand();
    Event::fake([GameCatalogued::class, GameRetired::class]);

    $game = gameCatalogueSystem()->dispatch(SaveGame::class, (string) $brand->getKey(), gameOpsGameInput());

    expect($game->brand_id)->toBe($brand->getKey())
        ->and($game->engine)->toBe(GameEngine::Cs2)
        ->and($game->is_active)->toBeTrue()
        ->and(GameMode::query()->where('game_id', $game->getKey())->pluck('key')->all())->toBe(['competitive', 'wingman']);

    Event::assertDispatchedTimes(GameCatalogued::class, 1);
    Event::assertDispatched(GameCatalogued::class, fn (GameCatalogued $event): bool => $event->gameId === (string) $game->getKey()
        && $event->brandId === (string) $brand->getKey()
        && $event->name === 'Counter-Strike 2'
        && $event->slug === 'cs2'
        && $event->iconMediaId === null
        && $event->engine === 'cs2'
        && $event->modes === [
            ['key' => 'competitive', 'name' => 'Competitive 5v5', 'teamSize' => 5, 'capabilities' => gameCatalogueCs2Capabilities()],
            ['key' => 'wingman', 'name' => 'Wingman 2v2', 'teamSize' => 2, 'capabilities' => gameCatalogueCs2Capabilities()],
        ]);
    Event::assertNotDispatched(GameRetired::class);
});

it('syncs modes on update: keeps a mode it is sent, never changes a saved key, deletes what is left out', function (): void {
    $brand = $this->withBrand();
    $game = gameCatalogueSystem()->dispatch(SaveGame::class, (string) $brand->getKey(), gameOpsGameInput());

    $competitive = GameMode::query()->where('game_id', $game->getKey())->where('key', 'competitive')->sole();

    gameCatalogueSystem()->dispatch(SaveGame::class, (string) $brand->getKey(), gameOpsGameInput([], [
        // The saved mode, renamed and given a new key — the key must not move:
        // disciplines store it (design §4.1).
        ['id' => $competitive->getKey(), 'key' => 'renamed', 'name' => 'Competitive MR12', 'teamSize' => 5, 'spawnpointTemplate' => 'cs2-competitive', 'ttlSeconds' => 9000, 'leadMinutes' => 15],
        ['key' => 'retakes', 'name' => 'Retakes', 'teamSize' => 4, 'spawnpointTemplate' => 'cs2-retakes', 'ttlSeconds' => 3600, 'leadMinutes' => 5],
    ]), $game);

    $modes = GameMode::query()->where('game_id', $game->getKey())->orderBy('sort_order')->get();

    // Derivation: `wingman` was left out and is deleted; the kept mode keeps
    // its id and key `competitive`; `retakes` is new and second.
    expect($modes->pluck('key')->all())->toBe(['competitive', 'retakes'])
        ->and($modes[0]->getKey())->toBe($competitive->getKey())
        ->and($modes[0]->name)->toBe('Competitive MR12')
        ->and($modes[0]->ttl_seconds)->toBe(9000)
        ->and($modes[0]->lead_minutes)->toBe(15)
        ->and($modes[1]->sort_order)->toBe(1);
});

it('refuses a slug the brand already uses, but not another brand\'s', function (): void {
    $home = $this->withBrand();
    gameCatalogueSystem()->dispatch(SaveGame::class, (string) $home->getKey(), gameOpsGameInput());

    expect(fn () => gameCatalogueSystem()->dispatch(SaveGame::class, (string) $home->getKey(), gameOpsGameInput()))
        ->toThrow(ValidationException::class);

    $other = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'gameops-catalogue-other']);
    $this->withBrand($other);

    $game = gameCatalogueSystem()->dispatch(SaveGame::class, (string) $other->getKey(), gameOpsGameInput());

    expect($game->brand_id)->toBe($other->getKey());
});

it('refuses two modes with the same key in one game', function (): void {
    $brand = $this->withBrand();

    $mode = ['key' => 'competitive', 'name' => 'A', 'teamSize' => 5, 'spawnpointTemplate' => 'cs2-competitive', 'ttlSeconds' => 7200, 'leadMinutes' => 10];

    expect(fn () => gameCatalogueSystem()->dispatch(SaveGame::class, (string) $brand->getKey(), gameOpsGameInput([], [$mode, [...$mode, 'name' => 'B']])))
        ->toThrow(ValidationException::class);

    expect(Game::query()->count())->toBe(0);
});

it('validates a mode\'s key, Spawnpoint template and TTL in the form object', function (array $override): void {
    expect(fn () => GameInput::validateAndCreate([
        'name' => 'Counter-Strike 2', 'slug' => 'cs2', 'engine' => 'cs2',
        'modes' => [[...['key' => 'competitive', 'name' => 'Competitive', 'teamSize' => 5, 'spawnpointTemplate' => 'cs2-competitive', 'ttlSeconds' => 7200, 'leadMinutes' => 10], ...$override]],
    ]))->toThrow(ValidationException::class);
})->with([
    'key with a capital' => [['key' => 'Competitive']],
    'template not an RFC 1123 label' => [['spawnpointTemplate' => 'CS2_competitive']],
    'TTL below Spawnpoint\'s minimum' => [['ttlSeconds' => 59]],
    'team of zero' => [['teamSize' => 0]],
]);

it('retires a game and announces it', function (): void {
    $brand = $this->withBrand();
    $game = gameCatalogueSystem()->dispatch(SaveGame::class, (string) $brand->getKey(), gameOpsGameInput());

    Event::fake([GameRetired::class]);

    gameCatalogueSystem()->dispatch(RetireGame::class, $game);

    expect($game->refresh()->is_active)->toBeFalse();
    Event::assertDispatched(GameRetired::class, fn (GameRetired $event): bool => $event->gameId === (string) $game->getKey()
        && $event->brandId === (string) $brand->getKey());
});

it('re-announces the whole catalogue from the command, one event per game, retired ones as GameRetired', function (): void {
    $home = $this->withBrand();
    $active = Game::factory()->create(['slug' => 'cs2']);
    GameMode::factory()->create(['game_id' => $active->getKey(), 'key' => 'competitive']);
    Game::factory()->retired()->create(['slug' => 'cs-go']);

    $other = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'gameops-announce-other']);
    $this->withBrand($other);
    Game::factory()->create(['slug' => 'cs2']);

    Event::fake([GameCatalogued::class, GameRetired::class]);

    $this->artisan('game-ops:announce-catalogue')->expectsOutputToContain('3')->assertSuccessful();

    Event::assertDispatchedTimes(GameCatalogued::class, 2);
    Event::assertDispatchedTimes(GameRetired::class, 1);
    Event::assertDispatched(GameCatalogued::class, fn (GameCatalogued $event): bool => $event->gameId === (string) $active->getKey()
        && $event->modes === [['key' => 'competitive', 'name' => 'Competitive 5v5', 'teamSize' => 5, 'capabilities' => gameCatalogueCs2Capabilities()]]);

    Event::fake([GameCatalogued::class, GameRetired::class]);

    $this->artisan('game-ops:announce-catalogue', ['--brand' => (string) $home->getKey()])->assertSuccessful();

    Event::assertDispatchedTimes(GameCatalogued::class, 1);
    Event::assertDispatchedTimes(GameRetired::class, 1);
});

it('refuses a person without the capability, and a person with it outside a console scope', function (): void {
    $brand = $this->withBrand();

    $this->actingAs(User::factory()->create());

    expect(fn () => app(ActionDispatcher::class)->dispatch(SaveGame::class, (string) $brand->getKey(), gameOpsGameInput()))
        ->toThrow(AuthorizationDenied::class);

    // Derivation: outside a console request neither the operator's
    // permission team nor a console scope is resolved, so the capability
    // check or `AuthorizesBrandRows` (a person writes only for a brand of a
    // *resolved* console scope) refuses — never a silent write.
    [, $admin] = gameOpsConsoleOperator($brand);
    $this->actingAs($admin);

    expect(fn () => app(ActionDispatcher::class)->dispatch(SaveGame::class, (string) $brand->getKey(), gameOpsGameInput()))
        ->toThrow(AuthorizationDenied::class);

    expect(Game::query()->count())->toBe(0);
});

it('stamps the brand, and keeps other brands\' games out of reach', function (): void {
    $home = $this->withBrand();
    Game::factory()->create(['name' => 'Mine']);

    $other = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'gameops-scope-other']);
    $this->withBrand($other);
    Game::factory()->create(['name' => 'Theirs']);

    $this->withBrand($home);

    expect(Game::query()->pluck('name')->all())->toBe(['Mine']);
});

it('refuses an icon from another brand\'s media library', function (): void {
    $brand = $this->withBrand();

    expect(fn () => gameCatalogueSystem()->dispatch(SaveGame::class, (string) $brand->getKey(), gameOpsGameInput(['iconMediaId' => (string) Str::ulid()])))
        ->toThrow(ValidationException::class);
});

it('lets a save drop a mode and add the same key again, announcing it once', function (): void {
    $brand = $this->withBrand();
    $game = gameCatalogueSystem()->dispatch(SaveGame::class, (string) $brand->getKey(), gameOpsGameInput());
    $wingman = GameMode::query()->where('game_id', $game->getKey())->where('key', 'wingman')->sole();

    Event::fake([GameCatalogued::class, GameRetired::class]);

    gameCatalogueSystem()->dispatch(SaveGame::class, (string) $brand->getKey(), gameOpsGameInput([], [
        ['key' => 'wingman', 'name' => 'Wingman again', 'teamSize' => 2, 'spawnpointTemplate' => 'cs2-wingman', 'ttlSeconds' => 3600, 'leadMinutes' => 10],
    ]), $game);

    $modes = GameMode::query()->where('game_id', $game->getKey())->get();

    expect($modes)->toHaveCount(1)
        ->and($modes[0]->key)->toBe('wingman')
        ->and($modes[0]->getKey())->not->toBe($wingman->getKey())
        ->and($modes[0]->name)->toBe('Wingman again');

    Event::assertDispatched(GameCatalogued::class, fn (GameCatalogued $event): bool => $event->modes === [['key' => 'wingman', 'name' => 'Wingman again', 'teamSize' => 2, 'capabilities' => gameCatalogueCs2Capabilities()]]);
});

// A2 (#780): a projection written before capabilities existed catches up
// through the backfill, which `konventix:migrate` runs on every deploy.
it('backfills each mode\'s capabilities into Competition\'s catalogue from the command, and a manual game offers nothing', function (): void {
    $brand = $this->withBrand();
    $cs2 = Game::factory()->create(['slug' => 'cs2']);
    GameMode::factory()->create(['game_id' => $cs2->getKey(), 'key' => 'competitive']);
    $manual = Game::factory()->create(['slug' => 'varo', 'name' => 'Minecraft Varo', 'engine' => GameEngine::Manual]);
    GameMode::factory()->create(['game_id' => $manual->getKey(), 'key' => 'varo']);

    // As 0.44 projected it: modes without capabilities.
    event(new GameCatalogued(
        gameId: (string) $cs2->getKey(),
        brandId: (string) $brand->getKey(),
        name: $cs2->name,
        slug: $cs2->slug,
        iconMediaId: null,
        engine: 'cs2',
        modes: [['key' => 'competitive', 'name' => 'Competitive 5v5', 'teamSize' => 5]],
    ));
    $entry = fn (Game $game): GameCatalogueEntry => GameCatalogueEntry::withoutBrandScope()->where('game_id', $game->getKey())->sole();

    expect($entry($cs2)->capabilities('competitive')->automated)->toBeFalse();

    $this->artisan('game-ops:announce-catalogue')->assertSuccessful();

    $capabilities = $entry($cs2)->capabilities('competitive');

    expect($entry($cs2)->modes[0]['capabilities'])->toBe(gameCatalogueCs2Capabilities())
        ->and($capabilities->automated)->toBeTrue()
        ->and($capabilities->needsMapPool())->toBeTrue()
        ->and($capabilities->requiredAccount)->toBe('steam')
        ->and($capabilities->sides)->toBe(2)
        ->and($entry($cs2)->capabilities('wingman')->automated)->toBeFalse()
        ->and($entry($cs2)->capabilities(null)->automated)->toBeFalse()
        ->and($entry($manual)->capabilities('varo')->toArray())->toBe([
            'automated' => false, 'reportsResults' => false, 'maps' => 'none', 'sides' => null, 'requiredAccount' => null, 'joinScheme' => null,
        ]);
});

it('refuses a person re-announcing the whole catalogue, and still lets the command do it', function (): void {
    $brand = $this->withBrand();
    Game::factory()->create();

    $this->actingAs(User::factory()->create());

    expect(fn () => app(ActionDispatcher::class)->dispatch(AnnounceCatalogue::class, null))
        ->toThrow(AuthorizationDenied::class);

    [, $admin] = gameOpsConsoleOperator($brand);
    $this->actingAs($admin);

    expect(fn () => app(ActionDispatcher::class)->dispatch(AnnounceCatalogue::class, null))
        ->toThrow(AuthorizationDenied::class);

    Event::fake([GameCatalogued::class, GameRetired::class]);

    $this->artisan('game-ops:announce-catalogue')->assertSuccessful();

    Event::assertDispatchedTimes(GameCatalogued::class, 1);
});

it('stores a mode\'s server commands trimmed and without blank lines, and null when none are left (#806)', function (): void {
    $brand = $this->withBrand();
    Event::fake([GameCatalogued::class, GameRetired::class]);

    $game = gameCatalogueSystem()->dispatch(SaveGame::class, (string) $brand->getKey(), gameOpsGameInput(modes: [
        ['key' => 'competitive', 'name' => 'Competitive 5v5', 'teamSize' => 5, 'spawnpointTemplate' => 'cs2-competitive', 'ttlSeconds' => 7200, 'leadMinutes' => 10, 'serverCommands' => ['  ', '']],
        ['key' => 'wingman', 'name' => 'Wingman 2v2', 'teamSize' => 2, 'spawnpointTemplate' => 'cs2-wingman', 'ttlSeconds' => 3600, 'leadMinutes' => 10, 'serverCommands' => [' game_type 0 ', '', 'game_mode 2', 'mp_maxrounds 16']],
    ]));

    $modes = GameMode::query()->where('game_id', $game->getKey())->get()->keyBy('key');

    expect($modes['wingman']->server_commands)->toBe(['game_type 0', 'game_mode 2', 'mp_maxrounds 16'])
        ->and($modes['competitive']->server_commands)->toBeNull();
});

it('refuses a server command that carries a line break or is too long (#806)', function (array $commands): void {
    expect(fn () => GameInput::validateAndCreate([
        'name' => 'Counter-Strike 2', 'slug' => 'cs2', 'engine' => 'cs2',
        'modes' => [['key' => 'wingman', 'name' => 'Wingman 2v2', 'teamSize' => 2, 'spawnpointTemplate' => 'cs2-wingman', 'ttlSeconds' => 3600, 'leadMinutes' => 10, 'serverCommands' => $commands]],
    ]))->toThrow(ValidationException::class);

    // The same mode with a well-formed list passes.
    expect(GameInput::validateAndCreate([
        'name' => 'Counter-Strike 2', 'slug' => 'cs2', 'engine' => 'cs2',
        'modes' => [['key' => 'wingman', 'name' => 'Wingman 2v2', 'teamSize' => 2, 'spawnpointTemplate' => 'cs2-wingman', 'ttlSeconds' => 3600, 'leadMinutes' => 10, 'serverCommands' => ['game_mode 2']]],
    ])->modes[0]->serverCommands)->toBe(['game_mode 2']);
})->with([
    'a second command behind a line break' => [["game_mode 2\nquit"]],
    'longer than 200 characters' => [[str_repeat('a', 201)]],
    'more than 40 commands' => [array_fill(0, 41, 'mp_maxrounds 16')],
]);
