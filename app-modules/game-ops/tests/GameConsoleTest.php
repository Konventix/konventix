<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Konventix\GameOps\Events\GameCatalogued;
use Konventix\GameOps\Events\GameRetired;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * The games console (design §11 "Games", D-GOP-15): reads through
 * `GamesQuery`, writes through the dispatcher, 404 outside the scope or with
 * the module off for every brand, 403 without the capability. Rows are
 * created before the first admin-host request, which resolves no brand
 * (.ai/rules/tests.md).
 */
it('answers 404 while no brand in scope runs GameOps and 403 without the capability', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = gameOpsConsoleOperator($brand);
    $stranger = brandConsoleUser($brand, ['platform.access-admin']);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/game-ops/games")->assertNotFound();

    $this->activateModule('game-ops', $brand);

    $this->actingAs($stranger)->get("http://{$operator->admin_host}/admin/game-ops/games")->assertForbidden();
    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/game-ops/games")->assertOk();
});

it('lists the scope\'s games with their mode count and status', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('game-ops', $brand);
    $cs2 = Game::factory()->create(['name' => 'Counter-Strike 2']);
    GameMode::factory()->count(2)->create(['game_id' => $cs2->getKey()]);
    Game::factory()->retired()->create(['name' => 'Age of Empires II']);
    [$operator, $admin] = gameOpsConsoleOperator($brand);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/game-ops/games")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/game-ops/games/Index')
            ->has('games.data', 2)
            // Derivation: default sort is name ascending.
            ->where('games.data.0.name', 'Age of Empires II')
            ->where('games.data.0.isActive', false)
            ->where('games.data.1.name', 'Counter-Strike 2')
            ->where('games.data.1.modeCount', 2)
            ->where('brands.0.id', $brand->getKey()));
});

it('creates a game under the chosen brand and opens its editor', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('game-ops', $brand);
    [$operator, $admin] = gameOpsConsoleOperator($brand);
    Event::fake([GameCatalogued::class]);

    $response = $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/game-ops/games", [
        'brand_id' => $brand->getKey(),
        'name' => 'Counter-Strike 2',
        'slug' => 'cs2',
        'engine' => 'cs2',
    ]);

    $game = Game::withoutBrandScope()->where('slug', 'cs2')->sole();

    $response->assertSessionHasNoErrors()->assertRedirect("http://{$operator->admin_host}/admin/game-ops/games/{$game->getKey()}/edit");
    expect($game->brand_id)->toBe($brand->getKey());
    Event::assertDispatched(GameCatalogued::class, fn (GameCatalogued $event): bool => $event->modes === []);
});

it('edits a game\'s modes and announces the result', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('game-ops', $brand);
    $game = Game::factory()->create(['name' => 'Counter-Strike 2', 'slug' => 'cs2']);
    $mode = GameMode::factory()->create(['game_id' => $game->getKey(), 'key' => 'competitive', 'name' => 'Competitive']);
    [$operator, $admin] = gameOpsConsoleOperator($brand);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/game-ops/games/{$game->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/game-ops/games/Edit')
            ->where('game.id', $game->getKey())
            ->where('game.modes.0.key', 'competitive')
            ->where('game.modes.0.spawnpointTemplate', 'cs2-competitive')
            ->where('can.retire', true));

    Event::fake([GameCatalogued::class]);

    $this->actingAs($admin)->put("http://{$operator->admin_host}/admin/game-ops/games/{$game->getKey()}", [
        'name' => 'Counter-Strike 2',
        'slug' => 'cs2',
        'engine' => 'cs2',
        'isActive' => true,
        'modes' => [
            ['id' => $mode->getKey(), 'key' => 'competitive', 'name' => 'Competitive MR12', 'teamSize' => 5, 'spawnpointTemplate' => 'cs2-competitive', 'ttlSeconds' => 7200, 'leadMinutes' => 10],
            ['key' => 'wingman', 'name' => 'Wingman', 'teamSize' => 2, 'spawnpointTemplate' => 'cs2-wingman', 'ttlSeconds' => 3600, 'leadMinutes' => 10],
        ],
    ])->assertSessionHasNoErrors()->assertRedirect();

    expect(GameMode::withoutBrandScope()->where('game_id', $game->getKey())->orderBy('sort_order')->pluck('name')->all())
        ->toBe(['Competitive MR12', 'Wingman']);
    Event::assertDispatched(GameCatalogued::class, fn (GameCatalogued $event): bool => count($event->modes) === 2);
});

it('reports a bad mode field under its own key', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('game-ops', $brand);
    $game = Game::factory()->create(['slug' => 'cs2']);
    [$operator, $admin] = gameOpsConsoleOperator($brand);

    $this->actingAs($admin)->put("http://{$operator->admin_host}/admin/game-ops/games/{$game->getKey()}", [
        'name' => 'Counter-Strike 2', 'slug' => 'cs2', 'engine' => 'cs2', 'isActive' => true,
        'modes' => [['key' => 'competitive', 'name' => 'Competitive', 'teamSize' => 5, 'spawnpointTemplate' => 'Not A Label', 'ttlSeconds' => 7200, 'leadMinutes' => 10]],
    ])->assertSessionHasErrors('modes.0.spawnpointTemplate');
});

it('retires a game', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('game-ops', $brand);
    $game = Game::factory()->create();
    [$operator, $admin] = gameOpsConsoleOperator($brand);
    Event::fake([GameRetired::class]);

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/game-ops/games/{$game->getKey()}/retire")
        ->assertRedirect();

    expect($game->refresh()->is_active)->toBeFalse();
    Event::assertDispatched(GameRetired::class);
});

it('answers 404 for a game outside a brand user\'s scope, and the module page for a visible brand with GameOps off', function (): void {
    $home = $this->withBrand();
    $this->activateModule('game-ops', $home);
    [$operator] = gameOpsConsoleOperator($home);

    $other = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'gameops-console-other']);
    $this->withBrand($other);
    $this->activateModule('game-ops', $other);
    $theirs = Game::factory()->create();

    $this->withBrand($home);
    $mine = Game::factory()->create();

    // A brand user of `$home` only: `$other` is outside their console scope.
    $scoped = brandConsoleUser($home, ['platform.access-admin', 'game-ops.manage-catalogue']);

    $this->actingAs($scoped)->get("http://{$operator->admin_host}/admin/game-ops/games/{$theirs->getKey()}/edit")->assertNotFound();
    $this->actingAs($scoped)->put("http://{$operator->admin_host}/admin/game-ops/games/{$theirs->getKey()}", ['name' => 'X'])->assertNotFound();
    $this->actingAs($scoped)->get("http://{$operator->admin_host}/admin/game-ops/games/{$mine->getKey()}/edit")->assertOk();

    // Switched off for `$home`: still a 404 status, rendered as the
    // "module not enabled" page (#420) rather than a bare one.
    $this->withBrand($home);
    Feature::for($home)->deactivate(app(ModuleGate::class)->featureName('game-ops'));

    $this->actingAs($scoped)->get("http://{$operator->admin_host}/admin/game-ops/games/{$mine->getKey()}/edit")->assertNotFound();
});
