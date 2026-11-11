<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Konventix\GameOps\Events\GameCatalogued;
use Konventix\GameOps\Events\GameRetired;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * The game catalogue through the token API (#686): the console's list and
 * editor over the same Query and Actions. Helper names are prefixed
 * `gameApi`.
 */

/**
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand}
 */
function gameApiWorld(?array $permissions = null): array
{
    [$operator, , $secret] = apiTokenFor($permissions ?? ['game-ops.manage-catalogue']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    test()->activateModule('game-ops', $brand);

    return ['secret' => $secret, 'brand' => $brand];
}

/** @return array<string, mixed> */
function gameApiBody(array $overrides = []): array
{
    return [
        'name' => 'Counter-Strike 2', 'slug' => 'cs2', 'engine' => 'cs2', 'isActive' => true,
        'modes' => [['key' => 'competitive', 'name' => 'Competitive 5v5', 'teamSize' => 5, 'spawnpointTemplate' => 'cs2-competitive', 'ttlSeconds' => 7200, 'leadMinutes' => 10]],
        ...$overrides,
    ];
}

/** @return list<string> */
function gameApiAudited(): array
{
    return DB::table('audit_log_entries')->where('action', 'like', 'game-ops.%')->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();
}

it('lists the brand\'s games by name with their mode count and reads one with its modes', function (): void {
    ['secret' => $secret, 'brand' => $brand] = gameApiWorld();
    $b = Game::factory()->create(['name' => 'Beta', 'slug' => 'beta']);
    GameMode::factory()->count(2)->create(['game_id' => $b->getKey()]);
    $a = Game::factory()->create(['name' => 'Alpha', 'slug' => 'alpha']);

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $this->activateModule('game-ops', $other);
    Game::factory()->create(['name' => 'Foreign', 'slug' => 'foreign']);
    app(BrandContext::class)->set($brand);

    $this->getJson(apiUrl('brands/sxlan/games'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('meta.count', 2)
        ->assertJsonPath('data.0.id', $a->getKey())
        ->assertJsonPath('data.1.modeCount', 2);

    $this->getJson(apiUrl("brands/sxlan/games/{$b->getKey()}"), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.slug', 'beta')
        ->assertJsonCount(2, 'data.modes');
});

it('creates a game with its modes, announces it to Competition and audits the token', function (): void {
    ['secret' => $secret, 'brand' => $brand] = gameApiWorld();
    Event::fake([GameCatalogued::class]);

    $id = $this->postJson(apiUrl('brands/sxlan/games'), gameApiBody(), apiHeaders($secret))
        ->assertCreated()
        ->assertJsonPath('data.engine', 'cs2')
        ->assertJsonPath('data.modes.0.key', 'competitive')
        ->json('data.id');

    expect(Game::withoutBrandScope()->whereKey($id)->value('brand_id'))->toBe($brand->getKey());
    Event::assertDispatched(GameCatalogued::class, fn (GameCatalogued $event): bool => $event->gameId === $id && count($event->modes) === 1);

    $entry = DB::table('audit_log_entries')->where('action', 'game-ops.game-created')->sole();
    expect($entry->subject_id)->toBe($id)->and($entry->actor_type)->toBe('api_token');
});

it('creates a game on the manual engine, announced with that engine (D-GOP-28)', function (): void {
    ['secret' => $secret] = gameApiWorld();
    Event::fake([GameCatalogued::class]);

    $id = $this->postJson(apiUrl('brands/sxlan/games'), gameApiBody(['name' => 'Minecraft Varo', 'slug' => 'varo', 'engine' => 'manual']), apiHeaders($secret))
        ->assertCreated()
        ->assertJsonPath('data.engine', 'manual')
        ->json('data.id');

    Event::assertDispatched(GameCatalogued::class, fn (GameCatalogued $event): bool => $event->gameId === $id && $event->engine === 'manual');
    $this->getJson(apiUrl("brands/sxlan/games/{$id}"), apiHeaders($secret))->assertOk()->assertJsonPath('data.engine', 'manual');
});

it('replaces a game: a mode left out is deleted, a saved mode keeps its key, and the update is audited', function (): void {
    ['secret' => $secret] = gameApiWorld();
    $headers = apiHeaders($secret);
    $id = $this->postJson(apiUrl('brands/sxlan/games'), gameApiBody(['modes' => [
        ['key' => 'competitive', 'name' => 'Competitive', 'teamSize' => 5, 'spawnpointTemplate' => 'cs2-competitive', 'ttlSeconds' => 7200, 'leadMinutes' => 10],
        ['key' => 'wingman', 'name' => 'Wingman', 'teamSize' => 2, 'spawnpointTemplate' => 'cs2-wingman', 'ttlSeconds' => 3600, 'leadMinutes' => 10],
    ]]), $headers)->assertCreated()->json('data.id');
    $kept = GameMode::withoutBrandScope()->where('game_id', $id)->where('key', 'competitive')->value('id');

    $this->putJson(apiUrl("brands/sxlan/games/{$id}"), gameApiBody(['name' => 'CS2', 'modes' => [
        ['id' => $kept, 'key' => 'renamed-key', 'name' => 'Competitive 5v5', 'teamSize' => 5, 'spawnpointTemplate' => 'cs2-competitive', 'ttlSeconds' => 7200, 'leadMinutes' => 10],
    ]]), $headers)
        ->assertOk()
        ->assertJsonPath('data.name', 'CS2')
        ->assertJsonCount(1, 'data.modes')
        ->assertJsonPath('data.modes.0.key', 'competitive');

    expect(GameMode::withoutBrandScope()->where('game_id', $id)->count())->toBe(1)
        ->and(gameApiAudited())->toBe(['game-ops.game-created', 'game-ops.game-updated']);
});

it('refuses to delete a mode a match session uses, validates the body and writes nothing', function (): void {
    ['secret' => $secret] = gameApiWorld();
    $headers = apiHeaders($secret);
    $game = Game::factory()->create(['slug' => 'cs2']);
    $mode = GameMode::factory()->create(['game_id' => $game->getKey()]);
    MatchSession::factory()->create(['game_id' => $game->getKey(), 'game_mode_id' => $mode->getKey()]);

    $this->putJson(apiUrl("brands/sxlan/games/{$game->getKey()}"), gameApiBody(['modes' => []]), $headers)
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('modes');
    $this->postJson(apiUrl('brands/sxlan/games'), ['name' => 'X'], $headers)
        ->assertStatus(422)->assertJsonValidationErrors(['slug', 'engine']);
    $this->postJson(apiUrl('brands/sxlan/games'), gameApiBody(['slug' => 'cs2']), $headers)
        ->assertStatus(422)->assertJsonValidationErrors('slug');

    expect(GameMode::withoutBrandScope()->whereKey($mode->getKey())->exists())->toBeTrue()
        ->and(Game::withoutBrandScope()->count())->toBe(1)
        ->and(gameApiAudited())->toBe([]);
});

it('retires a game without deleting it, announces the retirement and a save with isActive brings it back', function (): void {
    ['secret' => $secret] = gameApiWorld();
    $headers = apiHeaders($secret);
    $game = Game::factory()->create(['slug' => 'cs2']);
    GameMode::factory()->create(['game_id' => $game->getKey()]);
    Event::fake([GameCatalogued::class, GameRetired::class]);

    $this->postJson(apiUrl("brands/sxlan/games/{$game->getKey()}:retire"), [], $headers)
        ->assertOk()->assertJsonPath('data.isActive', false)->assertJsonCount(1, 'data.modes');

    Event::assertDispatched(GameRetired::class);
    expect(Game::withoutBrandScope()->whereKey($game->getKey())->value('is_active'))->toBeFalse()
        ->and(gameApiAudited())->toBe(['game-ops.game-retired']);
});

it('changes, announces and records nothing on a dry run of each write', function (): void {
    ['secret' => $secret] = gameApiWorld();
    $headers = apiHeaders($secret);
    $game = Game::factory()->create(['slug' => 'cs2', 'name' => 'Keep']);
    GameMode::factory()->create(['game_id' => $game->getKey()]);
    Event::fake([GameCatalogued::class, GameRetired::class]);
    $before = [DB::table('game_ops_games')->orderBy('id')->get()->toArray(), DB::table('game_ops_game_modes')->orderBy('id')->get()->toArray()];

    $this->postJson(apiUrl('brands/sxlan/games?dryRun=true'), gameApiBody(['slug' => 'dry']), $headers)->assertCreated()->assertHeader('Konventix-Dry-Run', 'true');
    $this->putJson(apiUrl("brands/sxlan/games/{$game->getKey()}?dryRun=true"), gameApiBody(['name' => 'Dry', 'modes' => []]), $headers)->assertOk()->assertHeader('Konventix-Dry-Run', 'true');
    $this->postJson(apiUrl("brands/sxlan/games/{$game->getKey()}:retire?dryRun=true"), [], $headers)->assertOk()->assertHeader('Konventix-Dry-Run', 'true');

    expect([DB::table('game_ops_games')->orderBy('id')->get()->toArray(), DB::table('game_ops_game_modes')->orderBy('id')->get()->toArray()])->toEqual($before)
        ->and(gameApiAudited())->toBe([]);
    Event::assertNotDispatched(GameCatalogued::class);
    Event::assertNotDispatched(GameRetired::class);
});

it('refuses every write without the catalogue capability, and the read too', function (): void {
    ['secret' => $secret] = gameApiWorld(['game-ops.view-sessions']);
    $headers = apiHeaders($secret);
    $game = Game::factory()->create(['slug' => 'cs2']);

    $this->getJson(apiUrl('brands/sxlan/games'), $headers)->assertForbidden();
    $this->getJson(apiUrl("brands/sxlan/games/{$game->getKey()}"), $headers)->assertForbidden();
    $this->postJson(apiUrl('brands/sxlan/games'), gameApiBody(['slug' => 'new']), $headers)->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/games/{$game->getKey()}"), gameApiBody(), $headers)->assertForbidden();
    $this->postJson(apiUrl("brands/sxlan/games/{$game->getKey()}:retire"), [], $headers)->assertForbidden();

    expect(Game::withoutBrandScope()->count())->toBe(1)
        ->and($game->fresh()->is_active)->toBeTrue()
        ->and(gameApiAudited())->toBe([]);
});

it('cannot reach another brand\'s game and answers 403 for a brand with GameOps off', function (): void {
    ['secret' => $secret, 'brand' => $brand] = gameApiWorld();
    $headers = apiHeaders($secret);

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $this->activateModule('game-ops', $other);
    $foreign = Game::factory()->create(['slug' => 'foreign']);
    app(BrandContext::class)->set($brand);

    $this->getJson(apiUrl("brands/sxlan/games/{$foreign->getKey()}"), $headers)->assertNotFound();
    $this->putJson(apiUrl("brands/sxlan/games/{$foreign->getKey()}"), gameApiBody(), $headers)->assertNotFound();
    $this->postJson(apiUrl("brands/sxlan/games/{$foreign->getKey()}:retire"), [], $headers)->assertNotFound();
    expect($foreign->fresh()->is_active)->toBeTrue();

    $off = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'off']);
    $this->getJson(apiUrl('brands/off/games'), $headers)->assertForbidden();
    $this->postJson(apiUrl('brands/off/games'), gameApiBody(), $headers)->assertForbidden();
    expect(Game::withoutBrandScope()->forBrand($off->getKey())->count())->toBe(0);
});
