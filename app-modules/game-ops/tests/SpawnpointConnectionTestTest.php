<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use Konventix\GameOps\Models\Game;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/*
 * "Test connection" (spec §11) asks Authentik for a fresh token and lists
 * Spawnpoint's templates; the outcome is stored on the row, shown as a
 * toast and never contains a secret. The mode editor offers the live
 * templates and falls back to free text when Spawnpoint is not there.
 */

/**
 * The asset version, which is only known once a request has run the Inertia
 * middleware (a partial reload without it answers 409). Call it before the
 * test's own `Http::fake()`: the page it loads renders through `Http`.
 */
function spawnpointInertiaVersion(): string
{
    test()->actingAs(test()->user)->get(test()->admin.'/game-ops/connections')->assertOk();
    app()->forgetScopedInstances();

    return (string) Inertia::getVersion();
}

/**
 * The headers of an Inertia partial reload of one prop (what the pages do
 * after mount).
 *
 * @return array<string, string>
 */
function spawnpointPartialHeaders(string $version, string $component, string $prop): array
{
    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $version,
        'X-Inertia-Partial-Component' => $component,
        'X-Inertia-Partial-Data' => $prop,
    ];
}

/**
 * Error pages render through the SSR gateway, which is an `Http` call too:
 * "nobody asked Spawnpoint or Authentik" is what these tests mean.
 */
function spawnpointAssertNotCalled(): void
{
    Http::assertNotSent(fn (Request $sent): bool => str_contains($sent->url(), 'spawnpoint-api') || str_contains($sent->url(), 'idp.example.test'));
}

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    // Task 4's helper: an operator-level console user on the GameOps admin host.
    [$this->operator, $this->user] = gameOpsConsoleOperator(
        $this->brand,
        ['platform.access-admin', 'game-ops.manage-connections', 'game-ops.manage-catalogue'],
    );
    $this->admin = "http://{$this->operator->admin_host}/admin";
    $this->connection = spawnpointConnection($this->brand);
});

it('tests a working connection and records the outcome', function (): void {
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => Http::response(['items' => [[
            'name' => 'cs2-competitive', 'game' => 'cs2', 'buildPolicy' => 'manual',
            'readyServers' => 2, 'defaultTTLSeconds' => 7200, 'maxTTLSeconds' => 21600,
        ]]]),
    ]);

    $this->actingAs($this->user)
        ->post("{$this->admin}/game-ops/connections/{$this->brand->getKey()}/spawnpoint/test")
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect($this->connection->refresh()->last_test_outcome)->toBe('ok')
        ->and($this->connection->last_tested_at)->not->toBeNull();
});

it('reports refused credentials as misconfigured without the password', function (): void {
    Http::fake([SPAWNPOINT_TEST_TOKEN_URL => Http::response(['error' => 'invalid_client'], 401)]);

    $this->actingAs($this->user)
        ->post("{$this->admin}/game-ops/connections/{$this->brand->getKey()}/spawnpoint/test")
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    expect($this->connection->refresh()->last_test_outcome)->toBe('misconfigured')
        ->and(json_encode(session()->all()))->not->toContain('app-password-secret');
});

it('needs the connections capability and the brand in scope', function (): void {
    [, $catalogueOnly] = gameOpsConsoleOperator($this->brand, ['platform.access-admin', 'game-ops.manage-catalogue']);
    $foreign = Brand::factory()->for(Operator::factory()->create())->create(); // another operator's brand: outside the console scope
    $this->activateModule('game-ops', $foreign);
    spawnpointConnection($foreign);
    Http::fake();

    $this->actingAs($catalogueOnly)
        ->post("{$this->admin}/game-ops/connections/{$this->brand->getKey()}/spawnpoint/test")
        ->assertForbidden();
    $this->actingAs($this->user)
        ->post("{$this->admin}/game-ops/connections/{$foreign->getKey()}/spawnpoint/test")
        ->assertNotFound();
    spawnpointAssertNotCalled();
});

it('offers the live templates to the mode editor and nothing when Spawnpoint is down', function (): void {
    $game = Game::factory()->create(['brand_id' => $this->brand->getKey()]);
    $version = spawnpointInertiaVersion();
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => Http::sequence()
            ->push(['items' => [[
                'name' => 'cs2-competitive', 'game' => 'cs2', 'buildPolicy' => 'manual', 'activeBuild' => 'cs2-1',
                'readyServers' => 3, 'defaultTTLSeconds' => 7200, 'maxTTLSeconds' => 21600,
            ]]])
            ->pushResponse(spawnpointProblemResponse(503, 'about:blank', 'Service Unavailable')),
    ]);

    $this->actingAs($this->user)
        ->get("{$this->admin}/game-ops/games/{$game->getKey()}/edit", spawnpointPartialHeaders($version, 'admin/game-ops/games/Edit', 'templates'))
        ->assertOk()
        ->assertJsonPath('props.templates.0.name', 'cs2-competitive')
        ->assertJsonPath('props.templates.0.readyServers', 3);

    cache()->flush();

    $this->actingAs($this->user)
        ->get("{$this->admin}/game-ops/games/{$game->getKey()}/edit", spawnpointPartialHeaders($version, 'admin/game-ops/games/Edit', 'templates'))
        ->assertOk()
        ->assertJsonPath('props.templates', null);
});

it('answers the module page for a visible brand with GameOps off and 404 for a kind it cannot test', function (): void {
    $off = Brand::factory()->create(['operator_id' => $this->brand->operator_id, 'slug' => 'gameops-test-connection-off']);
    spawnpointConnection($off);
    Http::fake();

    $this->actingAs($this->user)
        ->post("{$this->admin}/game-ops/connections/{$off->getKey()}/spawnpoint/test")
        ->assertNotFound()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('admin/ModuleInactive')->where('module', 'game-ops'));
    $this->actingAs($this->user)
        ->post("{$this->admin}/game-ops/connections/{$this->brand->getKey()}/stripe/test")
        ->assertNotFound();
    spawnpointAssertNotCalled();
});

it('answers 404 for a brand without a stored connection of that kind', function (): void {
    $this->connection->delete();
    Http::fake();

    $this->actingAs($this->user)
        ->post("{$this->admin}/game-ops/connections/{$this->brand->getKey()}/spawnpoint/test")
        ->assertNotFound();
    spawnpointAssertNotCalled();
});

it('lists the brand\'s templates on the connection card, and says so instead of failing when Spawnpoint does not answer', function (): void {
    $version = spawnpointInertiaVersion();
    Http::fake([
        SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(),
        SPAWNPOINT_TEST_BASE_URL.'/v1/templates' => Http::sequence()
            ->push(['items' => [[
                'name' => 'cs2-competitive', 'game' => 'cs2', 'buildPolicy' => 'manual', 'activeBuild' => 'cs2-1',
                'readyServers' => 3, 'defaultTTLSeconds' => 7200, 'maxTTLSeconds' => 21600,
            ]]])
            ->pushResponse(spawnpointProblemResponse(503, 'about:blank', 'Service Unavailable')),
    ]);
    $partial = spawnpointPartialHeaders($version, 'admin/game-ops/connections/Index', 'templates');

    $this->actingAs($this->user)
        ->get("{$this->admin}/game-ops/connections", $partial)
        ->assertOk()
        ->assertJsonPath("props.templates.{$this->brand->getKey()}.0.name", 'cs2-competitive')
        ->assertJsonPath("props.templates.{$this->brand->getKey()}.0.readyServers", 3)
        ->assertJsonPath("props.templates.{$this->brand->getKey()}.0.activeBuild", 'cs2-1')
        ->assertJsonPath("props.templates.{$this->brand->getKey()}.0.buildPolicy", 'manual')
        ->assertJsonPath("props.templates.{$this->brand->getKey()}.0.defaultTtlSeconds", 7200)
        ->assertJsonPath("props.templates.{$this->brand->getKey()}.0.maxTtlSeconds", 21600);

    cache()->flush();
    $this->app->forgetScopedInstances();

    $this->actingAs($this->user)
        ->get("{$this->admin}/game-ops/connections", $partial)
        ->assertOk()
        ->assertJsonPath("props.templates.{$this->brand->getKey()}", null);
});

it('tells the page which kinds it can test, and lists no templates for a brand without a Spawnpoint connection', function (): void {
    $this->connection->delete();
    Http::fake();

    $this->actingAs($this->user)
        ->get("{$this->admin}/game-ops/connections")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/game-ops/connections/Index')
            ->where('testable', ['spawnpoint', 'tmt2'])
            ->missing('templates'));
    spawnpointAssertNotCalled();
});
