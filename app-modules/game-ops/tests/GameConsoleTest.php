<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Konventix\GameOps\Events\GameCatalogued;
use Konventix\GameOps\Events\GameRetired;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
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

it('offers the manual engine and creates a game on it (D-GOP-28)', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('game-ops', $brand);
    [$operator, $admin] = gameOpsConsoleOperator($brand);
    Event::fake([GameCatalogued::class]);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/game-ops/games")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('engines', [
            ['value' => 'cs2', 'label' => 'CS2'],
            ['value' => 'manual', 'label' => 'Played by hand, no server'],
        ]));

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/game-ops/games", [
        'brand_id' => $brand->getKey(),
        'name' => 'Minecraft Varo',
        'slug' => 'varo',
        'engine' => 'manual',
    ])->assertSessionHasNoErrors();

    $game = Game::withoutBrandScope()->where('slug', 'varo')->sole();
    expect($game->engine->value)->toBe('manual');
    Event::assertDispatched(GameCatalogued::class, fn (GameCatalogued $event): bool => $event->engine === 'manual');

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/game-ops/games", [
        'brand_id' => $brand->getKey(), 'name' => 'Nope', 'slug' => 'nope', 'engine' => 'tmt3',
    ])->assertSessionHasErrors('engine');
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

/**
 * A home brand, a sibling of the same operator, a brand of another operator
 * (all three running GameOps) and a sibling with GameOps off, each with one
 * game. Rows come first: the first admin-host request resolves no brand.
 *
 * @return array{home: Brand, sibling: Brand, foreign: Brand, off: Brand, games: array<string, Game>}
 */
function gameOpsScopeFixture(): array
{
    $home = Brand::factory()->create();
    app(BrandContext::class)->set($home);
    Feature::for($home)->activate(app(ModuleGate::class)->featureName('game-ops'));
    $games = ['home' => Game::factory()->create(['name' => 'Home Game', 'slug' => 'home'])];

    $sibling = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'gameops-scope-sibling']);
    app(BrandContext::class)->set($sibling);
    Feature::for($sibling)->activate(app(ModuleGate::class)->featureName('game-ops'));
    $games['sibling'] = Game::factory()->create(['name' => 'Sibling Game', 'slug' => 'sibling']);

    $off = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'gameops-scope-off']);
    app(BrandContext::class)->set($off);
    $games['off'] = Game::factory()->create(['name' => 'Module Off Game', 'slug' => 'off']);

    $foreign = Brand::factory()->for(Operator::factory())->create(['slug' => 'gameops-scope-foreign']);
    app(BrandContext::class)->set($foreign);
    Feature::for($foreign)->activate(app(ModuleGate::class)->featureName('game-ops'));
    $games['foreign'] = Game::factory()->create(['name' => 'Foreign Game', 'slug' => 'foreign']);

    app(BrandContext::class)->set($home);

    return ['home' => $home, 'sibling' => $sibling, 'foreign' => $foreign, 'off' => $off, 'games' => $games];
}

it('lists only the games of brands in scope that run GameOps', function (): void {
    $scope = gameOpsScopeFixture();
    [$operator, $admin] = gameOpsConsoleOperator($scope['home']);
    $homeOnly = brandConsoleUser($scope['home'], ['platform.access-admin', 'game-ops.manage-catalogue']);
    $url = "http://{$operator->admin_host}/admin/game-ops/games";

    // Operator-level: both GameOps brands of the operator, nothing foreign, nothing module-off.
    $this->actingAs($admin)->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('games.data', 2)
            ->where('games.data.0.name', 'Home Game')
            ->where('games.data.1.name', 'Sibling Game'));

    $this->app->forgetScopedInstances();

    // Brand user of the home brand: the sibling is out of scope too.
    $this->actingAs($homeOnly)->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('games.data', 1)
            ->where('games.data.0.name', 'Home Game')
            ->has('brands', 1));
});

it('refuses to create a game under a brand the console user cannot see', function (): void {
    $scope = gameOpsScopeFixture();
    [$operator] = gameOpsConsoleOperator($scope['home']);
    $homeOnly = brandConsoleUser($scope['home'], ['platform.access-admin', 'game-ops.manage-catalogue']);
    $url = "http://{$operator->admin_host}/admin/game-ops/games";
    $form = fn (Brand $brand): array => ['brand_id' => $brand->getKey(), 'name' => 'Intruder', 'slug' => 'intruder', 'engine' => 'cs2'];

    // Not visible to this console user: the brand rule rejects it, no row.
    foreach (['sibling', 'foreign', 'off'] as $outside) {
        $this->actingAs($homeOnly)->post($url, $form($scope[$outside]))->assertSessionHasErrors('brand_id');
    }

    expect(Game::withoutBrandScope()->where('slug', 'intruder')->exists())->toBeFalse();
});

it('answers the module page for a visible module-off brand on store and retire, and 404 on retire outside the scope', function (): void {
    $scope = gameOpsScopeFixture();
    [$operator, $admin] = gameOpsConsoleOperator($scope['home']);
    $url = "http://{$operator->admin_host}/admin/game-ops/games";

    // The operator-level user sees the module-off sibling brand: module page, no row.
    $this->actingAs($admin)->post($url, ['brand_id' => $scope['off']->getKey(), 'name' => 'Intruder', 'slug' => 'intruder', 'engine' => 'cs2'])
        ->assertNotFound()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('admin/ModuleInactive')->where('module', 'game-ops'));
    expect(Game::withoutBrandScope()->where('slug', 'intruder')->exists())->toBeFalse();

    $this->actingAs($admin)->post("{$url}/{$scope['games']['off']->getKey()}/retire")
        ->assertNotFound()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('admin/ModuleInactive')->where('module', 'game-ops'));
    $this->actingAs($admin)->post("{$url}/{$scope['games']['foreign']->getKey()}/retire")->assertNotFound();

    $homeOnly = brandConsoleUser($scope['home'], ['platform.access-admin', 'game-ops.manage-catalogue']);
    $this->actingAs($homeOnly)->post("{$url}/{$scope['games']['sibling']->getKey()}/retire")->assertNotFound();

    foreach (['off', 'foreign', 'sibling'] as $key) {
        expect($scope['games'][$key]->refresh()->is_active)->toBeTrue();
    }
});

it('hands the editor a saved mode with its id, keeps that id on the next save, and shows a retired game as inactive', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('game-ops', $brand);
    $game = Game::factory()->create(['slug' => 'cs2']);
    [$operator, $admin] = gameOpsConsoleOperator($brand);
    $url = "http://{$operator->admin_host}/admin/game-ops/games/{$game->getKey()}";
    $body = fn (array $modes, bool $active = true): array => ['name' => 'Counter-Strike 2', 'slug' => 'cs2', 'engine' => 'cs2', 'isActive' => $active, 'modes' => $modes];
    $wingman = ['key' => 'wingman', 'name' => 'Wingman', 'teamSize' => 2, 'spawnpointTemplate' => 'cs2-wingman', 'ttlSeconds' => 3600, 'leadMinutes' => 10];

    $this->actingAs($admin)->put($url, $body([$wingman]))->assertSessionHasNoErrors();

    $savedId = null;
    $this->actingAs($admin)->get("{$url}/edit")->assertInertia(function (AssertableInertia $page) use (&$savedId): void {
        $page->where('game.modes.0.key', 'wingman')->whereType('game.modes.0.id', 'string');
        $savedId = $page->toArray()['props']['game']['modes'][0]['id'];
    });

    // The form re-seeded from those props sends the id back: same row, same id.
    $this->actingAs($admin)->put($url, $body([['id' => $savedId, ...$wingman, 'name' => 'Wingman 2v2']]))->assertSessionHasNoErrors();
    $mode = GameMode::withoutBrandScope()->where('game_id', $game->getKey())->sole();
    expect($mode->getKey())->toBe($savedId)->and($mode->name)->toBe('Wingman 2v2');

    $this->actingAs($admin)->post("{$url}/retire")->assertRedirect();
    $this->actingAs($admin)->get("{$url}/edit")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('game.isActive', false)
        ->where('can.retire', false));
});
