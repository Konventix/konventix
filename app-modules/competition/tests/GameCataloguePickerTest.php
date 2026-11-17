<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\GameCatalogueEntry;
use Konventix\GameOps\Events\GameRetired;
use Konventix\Platform\Models\Brand;

/**
 * The discipline's game picker (ADR-0062, GameOps design §9.1): Competition
 * projects GameOps' `GameCatalogued` / `GameRetired` into its own
 * `competition_game_catalogue` and never reads GameOps (ADR-0004). The
 * discipline stores the game, the mode key and its map pool — the sporting
 * rules stay here (D-GOP-08).
 */
it('projects a catalogued game once however often it is announced, and keeps the newest statement', function (): void {
    // Derivation: no activateModule() — the projection is ungated like every
    // projection in this module, so a brand switching tournaments on later
    // finds its games already there.
    $brand = $this->withBrand();
    $gameId = pickerTestAnnounce((string) $brand->getKey());
    pickerTestAnnounce((string) $brand->getKey(), $gameId, 'Counter-Strike 2 (LAN)');

    $entry = GameCatalogueEntry::withoutBrandScope()->where('game_id', $gameId)->sole();

    expect($entry->brand_id)->toBe($brand->getKey())
        ->and($entry->name)->toBe('Counter-Strike 2 (LAN)')
        ->and($entry->modes)->toBe([
            ['key' => 'competitive', 'name' => 'Competitive 5v5', 'teamSize' => 5, 'capabilities' => pickerTestCapabilities()],
            ['key' => 'wingman', 'name' => 'Wingman 2v2', 'teamSize' => 2, 'capabilities' => pickerTestCapabilities()],
        ])
        ->and($entry->retired_at)->toBeNull();
});

it('marks a retired game, ignores a retirement it never heard the game for, and un-retires on a new announcement', function (): void {
    $brand = $this->withBrand();
    $gameId = pickerTestAnnounce((string) $brand->getKey());

    event(new GameRetired(gameId: $gameId, brandId: (string) $brand->getKey()));
    event(new GameRetired(gameId: (string) Str::ulid(), brandId: (string) $brand->getKey()));

    expect(GameCatalogueEntry::withoutBrandScope()->where('game_id', $gameId)->sole()->retired_at)->not->toBeNull()
        ->and(GameCatalogueEntry::withoutBrandScope()->count())->toBe(1);

    pickerTestAnnounce((string) $brand->getKey(), $gameId);

    expect(GameCatalogueEntry::withoutBrandScope()->where('game_id', $gameId)->sole()->retired_at)->toBeNull();
});

it('offers the brand\'s live games and the discipline\'s own retired one, never another brand\'s', function (): void {
    $brand = $this->withBrand();
    $live = pickerTestAnnounce((string) $brand->getKey(), null, 'Counter-Strike 2');
    $retired = pickerTestAnnounce((string) $brand->getKey(), null, 'Counter-Strike: Source');
    $unused = pickerTestAnnounce((string) $brand->getKey(), null, 'Quake');
    event(new GameRetired(gameId: $retired, brandId: (string) $brand->getKey()));
    event(new GameRetired(gameId: $unused, brandId: (string) $brand->getKey()));

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'picker-other']);
    pickerTestAnnounce((string) $other->getKey(), null, 'Theirs');

    $discipline = Discipline::factory()->videoGame($retired)->create();
    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->get("http://admin.tournaments.test/admin/disciplines/{$discipline->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/disciplines/Edit')
            // Derivation: by name — "Counter-Strike 2" < "Counter-Strike: Source".
            ->has('catalogue', 2)
            ->where('catalogue.0.id', $live)
            ->where('catalogue.0.retired', false)
            ->where('catalogue.0.modes.1.key', 'wingman')
            // A2 (#780): the editor reads what a mode offers, not the engine.
            ->where('catalogue.0.modes.1.capabilities.maps', 'pool_at_least_best_of')
            ->where('catalogue.0.modes.1.capabilities.requiredAccount', 'steam')
            ->where('catalogue.1.id', $retired)
            ->where('catalogue.1.retired', true));
});

it('saves the game, its mode and a trimmed, de-duplicated map pool', function (): void {
    $brand = $this->withBrand();
    $gameId = pickerTestAnnounce((string) $brand->getKey());
    $discipline = Discipline::factory()->videoGame($gameId)->create(['slug' => 'cs2-5v5', 'team_size' => 5]);
    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->put("http://admin.tournaments.test/admin/disciplines/{$discipline->getKey()}", [
            'kind' => 'video_game',
            'name' => 'CS2 5v5',
            'slug' => 'cs2-5v5',
            'teamSize' => 5,
            'avgMatchMinutes' => 45,
            'allowDraws' => false,
            'gameId' => $gameId,
            'gameMode' => 'competitive',
            'mapPool' => ['de_mirage', ' de_inferno ', 'de_mirage', '3070923343/fy_pool_day'],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $discipline->refresh();

    expect($discipline->game_mode)->toBe('competitive')
        ->and($discipline->map_pool)->toBe(['de_mirage', 'de_inferno', '3070923343/fy_pool_day']);
});

it('refuses a mode the chosen game does not have, a mode without maps, and a map name the veto cannot carry', function (array $override, string $field): void {
    $brand = $this->withBrand();
    $gameId = pickerTestAnnounce((string) $brand->getKey());
    $discipline = Discipline::factory()->videoGame($gameId)->create(['slug' => 'cs2-refuse', 'team_size' => 5]);
    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->put("http://admin.tournaments.test/admin/disciplines/{$discipline->getKey()}", [
            'kind' => 'video_game', 'name' => 'CS2', 'slug' => 'cs2-refuse', 'teamSize' => 5,
            'avgMatchMinutes' => 45, 'allowDraws' => false, 'gameId' => $gameId,
            'gameMode' => 'competitive', 'mapPool' => ['de_mirage'],
            ...$override,
        ])
        ->assertSessionHasErrors($field);

    expect($discipline->refresh()->game_mode)->toBeNull();
})->with([
    'unknown mode' => [['gameMode' => 'deathmatch'], 'gameMode'],
    'mode of a game not in the catalogue' => [['gameId' => (string) Str::ulid()], 'gameMode'],
    'no maps' => [['mapPool' => []], 'mapPool'],
    'a map with a space' => [['mapPool' => ['de mirage']], 'mapPool.0'],
]);

it('keeps a hand-typed game id without a mode, as before the picker', function (): void {
    // ADR-0062: a video-game discipline can exist before its GameOps game
    // does; only a *mode* needs the catalogue.
    $this->withBrand();
    $discipline = Discipline::factory()->videoGame()->create(['slug' => 'legacy-game', 'team_size' => 5]);
    $legacyId = (string) Str::ulid();
    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->put("http://admin.tournaments.test/admin/disciplines/{$discipline->getKey()}", [
            'kind' => 'video_game', 'name' => 'Legacy', 'slug' => 'legacy-game', 'teamSize' => 5,
            'avgMatchMinutes' => 30, 'allowDraws' => false, 'gameId' => $legacyId,
        ])
        ->assertSessionHasNoErrors();

    expect($discipline->refresh()->game_id)->toBe($legacyId)
        ->and($discipline->game_mode)->toBeNull()
        ->and($discipline->map_pool)->toBeNull();
});

it('does not offer or accept another brand\'s game, and a brand user cannot touch a sibling brand\'s discipline', function (): void {
    $home = $this->withBrand();
    $homeGame = pickerTestAnnounce((string) $home->getKey(), null, 'Home game');
    $homeDiscipline = Discipline::factory()->videoGame($homeGame)->create(['slug' => 'home-cs', 'team_size' => 5]);

    $other = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'picker-sibling']);
    $this->withBrand($other);
    $otherGame = pickerTestAnnounce((string) $other->getKey(), null, 'Sibling game');
    $otherDiscipline = Discipline::factory()->videoGame($otherGame)->create(['slug' => 'other-cs', 'team_size' => 5]);

    [, $admin] = competitionOperator();
    $desk = brandConsoleUser($home, ['platform.access-admin', 'competition.manage-disciplines']);

    // The sibling's game, with a mode, on the home brand's discipline: the
    // catalogue lookup is per brand, so the mode is not found.
    $this->actingAs($admin)
        ->put("http://admin.tournaments.test/admin/disciplines/{$homeDiscipline->getKey()}", [
            'kind' => 'video_game', 'name' => 'CS2', 'slug' => 'home-cs', 'teamSize' => 5,
            'avgMatchMinutes' => 45, 'allowDraws' => false, 'gameId' => $otherGame,
            'gameMode' => 'competitive', 'mapPool' => ['de_mirage'],
        ])
        ->assertSessionHasErrors('gameMode');

    // Each editor offers its own brand's games only.
    $this->actingAs($admin)
        ->get("http://admin.tournaments.test/admin/disciplines/{$homeDiscipline->getKey()}/edit")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('catalogue', 1)
            ->where('catalogue.0.id', $homeGame));

    // A brand user of the home brand: 404 on the sibling's editor and write.
    $this->actingAs($desk)
        ->get("http://admin.tournaments.test/admin/disciplines/{$otherDiscipline->getKey()}/edit")
        ->assertNotFound();

    $this->actingAs($desk)
        ->put("http://admin.tournaments.test/admin/disciplines/{$otherDiscipline->getKey()}", [
            'kind' => 'video_game', 'name' => 'Hijack', 'slug' => 'other-cs', 'teamSize' => 5,
            'avgMatchMinutes' => 45, 'allowDraws' => false, 'gameId' => $otherGame,
            'gameMode' => 'competitive', 'mapPool' => ['de_mirage'],
        ])
        ->assertNotFound();

    expect($otherDiscipline->refresh()->game_mode)->toBeNull()
        ->and($otherDiscipline->name)->not->toBe('Hijack');
});

it('creates a discipline with a mode and a map pool through the dispatcher, and refuses a mode without the capability', function (): void {
    $brand = $this->withBrand();
    $gameId = pickerTestAnnounce((string) $brand->getKey());
    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->post('http://admin.tournaments.test/admin/disciplines', [
            'brand_id' => $brand->getKey(),
            'kind' => 'video_game', 'name' => 'CS2 Wingman', 'slug' => 'cs2-wingman', 'teamSize' => 2,
            'avgMatchMinutes' => 30, 'allowDraws' => false, 'gameId' => $gameId,
            'gameMode' => 'wingman', 'mapPool' => ['de_inferno', 'de_overpass'],
        ])
        ->assertSessionHasNoErrors();

    $discipline = Discipline::withoutBrandScope()->where('slug', 'cs2-wingman')->sole();

    expect($discipline->game_id)->toBe($gameId)
        ->and($discipline->game_mode)->toBe('wingman')
        ->and($discipline->map_pool)->toBe(['de_inferno', 'de_overpass']);

    $viewer = brandConsoleUser($brand, ['platform.access-admin', 'competition.view-competitions']);

    $this->actingAs($viewer)
        ->put("http://admin.tournaments.test/admin/disciplines/{$discipline->getKey()}", [
            'kind' => 'video_game', 'name' => 'Renamed', 'slug' => 'cs2-wingman', 'teamSize' => 2,
            'avgMatchMinutes' => 30, 'allowDraws' => false, 'gameId' => $gameId,
            'gameMode' => 'wingman', 'mapPool' => ['de_inferno'],
        ])
        ->assertForbidden();

    expect($discipline->refresh()->name)->toBe('CS2 Wingman');
});

it('stores no map pool without a game mode, and a retired game keeps its mode on save', function (): void {
    $brand = $this->withBrand();
    $gameId = pickerTestAnnounce((string) $brand->getKey());
    $discipline = Discipline::factory()->videoGame($gameId)->create(['slug' => 'cs2-nomode', 'team_size' => 5]);
    $discipline->forceFill(['game_mode' => 'competitive', 'map_pool' => ['de_mirage']])->save();
    [, $admin] = competitionOperator();

    $payload = [
        'kind' => 'video_game', 'name' => 'CS2', 'slug' => 'cs2-nomode', 'teamSize' => 5,
        'avgMatchMinutes' => 45, 'allowDraws' => false, 'gameId' => $gameId,
    ];

    // The game is retired since: the stored mode stays valid on save.
    event(new GameRetired(gameId: $gameId, brandId: (string) $brand->getKey()));

    $this->actingAs($admin)
        ->put("http://admin.tournaments.test/admin/disciplines/{$discipline->getKey()}", [
            ...$payload, 'gameMode' => 'competitive', 'mapPool' => ['de_mirage', 'de_nuke'],
        ])
        ->assertSessionHasNoErrors();

    expect($discipline->refresh()->game_mode)->toBe('competitive')
        ->and($discipline->map_pool)->toBe(['de_mirage', 'de_nuke']);

    // Clearing the mode drops the pool, even if the client still sends it.
    $this->actingAs($admin)
        ->put("http://admin.tournaments.test/admin/disciplines/{$discipline->getKey()}", [
            ...$payload, 'gameMode' => null, 'mapPool' => ['de_mirage'],
        ])
        ->assertSessionHasNoErrors();

    expect($discipline->refresh()->game_mode)->toBeNull()
        ->and($discipline->map_pool)->toBeNull();
});

it('needs no map pool for a game on the manual engine, over the console and the token API (#773)', function (): void {
    ['secret' => $secret, 'brand' => $brand] = competitionApiWorld();
    $manual = pickerTestAnnounce((string) $brand->getKey(), null, 'Table Tennis', 'manual');
    $cs2 = pickerTestAnnounce((string) $brand->getKey());
    [, $admin] = competitionOperator();

    $body = fn (string $slug, string $gameId, array $extra = []): array => [
        'kind' => 'video_game', 'name' => $slug, 'slug' => $slug, 'teamSize' => 2, 'avgMatchMinutes' => 20,
        'allowDraws' => false, 'gameId' => $gameId, 'gameMode' => 'wingman', 'brand_id' => (string) $brand->getKey(), ...$extra,
    ];

    // Console: no pool is accepted, and a pool sent anyway is not stored.
    $this->actingAs($admin)->post('http://admin.tournaments.test/admin/disciplines', $body('pong', $manual))
        ->assertSessionHasNoErrors();
    $this->actingAs($admin)->post('http://admin.tournaments.test/admin/disciplines', $body('pong-2', $manual, ['mapPool' => ['de_mirage']]))
        ->assertSessionHasNoErrors();

    expect(Discipline::withoutBrandScope()->where('slug', 'pong')->sole()->map_pool)->toBeNull()
        ->and(Discipline::withoutBrandScope()->where('slug', 'pong')->sole()->game_mode)->toBe('wingman')
        ->and(Discipline::withoutBrandScope()->where('slug', 'pong-2')->sole()->map_pool)->toBeNull();

    // Token API: the same Action.
    $this->postJson(competitionApiPath('disciplines'), $body('pong-api', $manual), apiHeaders($secret))
        ->assertCreated()
        ->assertJsonPath('data.mapPool', null);

    // A game that controls servers still needs its maps.
    $this->postJson(competitionApiPath('disciplines'), $body('cs-api', $cs2), apiHeaders($secret))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['mapPool']);
    $this->actingAs($admin)->post('http://admin.tournaments.test/admin/disciplines', $body('cs-console', $cs2))
        ->assertSessionHasErrors('mapPool');
});
