<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Konventix\GameOps\Actions\ReleaseDeployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * The "Game servers" console (spec B12): list, create, edit, enable and
 * disable, delete. Reads go through `StaticServersQuery`, writes through the
 * dispatcher; the secrets are write-only — the page learns whether each is
 * set, never what it is. Rows are created before the first admin-host
 * request, which resolves no brand (.ai/rules/tests.md).
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->game = Game::factory()->create(['name' => 'Counter-Strike 2']);
    [$this->operator, $this->admin] = gameOpsConsole($this->brand);
    $this->base = "http://{$this->operator->admin_host}/admin/game-ops/servers";
});

it('answers 403 without manage-servers and 404 while GameOps is off for every brand in scope', function (): void {
    $server = StaticServer::factory()->create();
    [, $viewer] = gameOpsConsoleOperator($this->brand, ['platform.access-admin', 'game-ops.view-sessions']);

    $this->actingAs($viewer)->get($this->base)->assertForbidden();
    $this->actingAs($viewer)->post($this->base, ['brand_id' => $this->brand->getKey(), ...gameOpsStaticServerInput()->toArray()])->assertForbidden();
    $this->actingAs($viewer)->put("{$this->base}/{$server->getKey()}", gameOpsStaticServerInput()->toArray())->assertForbidden();
    $this->actingAs($viewer)->post("{$this->base}/{$server->getKey()}/toggle", ['enabled' => false])->assertForbidden();
    $this->actingAs($viewer)->delete("{$this->base}/{$server->getKey()}")->assertForbidden();
    expect($server->refresh()->is_enabled)->toBeTrue();

    $this->app->forgetScopedInstances();
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));

    $this->actingAs($this->admin)->get($this->base)->assertNotFound();
});

it('lists the servers with game, address, state and the match that holds them', function (): void {
    StaticServer::factory()->create(['name' => 'Hall A', 'game_id' => $this->game->getKey(), 'host' => '10.99.1.5', 'port' => 27015, 'notes' => 'Behind the stage']);
    StaticServer::factory()->disabled()->create(['name' => 'Hall B']);
    $busy = StaticServer::factory()->create(['name' => 'Hall C']);
    $session = gameOpsNamedSession($this->game, 'Rocket', 'Aqua');
    gameOpsBookStaticServer($busy, $session);

    $this->actingAs($this->admin)->get($this->base)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/game-ops/servers/Index')
            ->has('servers.data', 3)
            // Derivation: the default sort is name ascending.
            ->where('servers.data.0.name', 'Hall A')
            ->where('servers.data.0.gameName', 'Counter-Strike 2')
            ->where('servers.data.0.host', '10.99.1.5')
            ->where('servers.data.0.port', 27015)
            ->where('servers.data.0.isEnabled', true)
            ->where('servers.data.0.inUseBy', null)
            ->where('servers.data.1.name', 'Hall B')
            ->where('servers.data.1.isEnabled', false)
            ->where('servers.data.1.gameName', null)
            ->where('servers.data.2.name', 'Hall C')
            ->where('servers.data.2.inUseBy', 'Rocket vs Aqua')
            ->where('servers.data.2.inUseSessionId', $session->getKey())
            ->where('brands.0.id', $this->brand->getKey())
            ->where('games.0.name', 'Counter-Strike 2'));
});

it('tells whether each secret is set and never what it is', function (): void {
    StaticServer::factory()->create(['name' => 'Hall A', 'secrets' => ['rcon_password' => 'static-rcon-secret']]);

    $response = $this->actingAs($this->admin)->get($this->base);

    $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('servers.data.0.rconPasswordSet', true)
        ->where('servers.data.0.serverPasswordSet', false)
        ->missing('servers.data.0.secrets')
        ->missing('servers.data.0.rconPassword'));

    expect($response->getContent())->not->toContain('static-rcon-secret');
});

it('creates a server under the chosen brand, encrypted, and flashes no password on a refused form', function (): void {
    $this->actingAs($this->admin)
        ->from($this->base)
        ->post($this->base, ['brand_id' => $this->brand->getKey(), 'name' => 'Hall A', 'host' => '10.99.1.5', 'port' => 'not-a-port', 'rconPassword' => 'rcon-secret-1', 'serverPassword' => 'join-secret-1'])
        ->assertSessionHasErrors('port');

    expect(session()->getOldInput())->not->toHaveKey('rconPassword')
        ->and(session()->getOldInput())->not->toHaveKey('serverPassword');

    $this->actingAs($this->admin)->post($this->base, [
        'brand_id' => $this->brand->getKey(),
        'name' => 'Hall A',
        'gameId' => $this->game->getKey(),
        'host' => '10.99.1.5',
        'port' => 27015,
        'tvPort' => 27020,
        'rconPassword' => 'rcon-secret-1',
        'serverPassword' => 'join-secret-1',
        'notes' => 'Behind the stage',
    ])->assertSessionHasNoErrors()->assertRedirect($this->base);

    $server = StaticServer::withoutBrandScope()->where('name', 'Hall A')->sole();

    expect($server->brand_id)->toBe($this->brand->getKey())
        ->and($server->game_id)->toBe($this->game->getKey())
        ->and($server->is_enabled)->toBeTrue()
        ->and($server->secret('rcon_password'))->toBe('rcon-secret-1')
        ->and((string) DB::table('game_ops_static_servers')->where('id', $server->getKey())->value('secrets'))->not->toContain('rcon-secret-1');
});

it('refuses a duplicate name and a bad host', function (): void {
    StaticServer::factory()->create(['name' => 'Hall A']);

    $this->actingAs($this->admin)->post($this->base, ['brand_id' => $this->brand->getKey(), 'name' => 'Hall A', 'host' => '10.99.1.5', 'port' => 27015])
        ->assertSessionHasErrors('name');
    $this->actingAs($this->admin)->post($this->base, ['brand_id' => $this->brand->getKey(), 'name' => 'Hall B', 'host' => 'bad host!', 'port' => 27015])
        ->assertSessionHasErrors('host');

    expect(StaticServer::withoutBrandScope()->count())->toBe(1);
});

it('updates a server, and a blank secret keeps the stored one', function (): void {
    $server = StaticServer::factory()->create(['name' => 'Hall A', 'host' => '10.99.1.5', 'port' => 27015]);

    $this->actingAs($this->admin)->put("{$this->base}/{$server->getKey()}", [
        'name' => 'Hall A2', 'host' => '10.99.1.5', 'port' => 27015, 'tvPort' => null, 'rconPassword' => '', 'serverPassword' => '', 'clearServerPassword' => true, 'notes' => null,
    ])->assertSessionHasNoErrors()->assertRedirect($this->base);

    $server->refresh();

    expect($server->name)->toBe('Hall A2')
        ->and($server->tv_port)->toBeNull()
        ->and($server->secret('rcon_password'))->toBe('static-rcon-secret')
        ->and($server->hasSecret('server_password'))->toBeFalse();
});

it('enables and disables a server', function (): void {
    $server = StaticServer::factory()->create();

    $this->actingAs($this->admin)->post("{$this->base}/{$server->getKey()}/toggle", ['enabled' => false])->assertRedirect();
    expect($server->refresh()->is_enabled)->toBeFalse();

    $this->actingAs($this->admin)->post("{$this->base}/{$server->getKey()}/toggle", ['enabled' => true])->assertRedirect();
    expect($server->refresh()->is_enabled)->toBeTrue();
});

it('refuses to delete a server a match holds, and deletes it once the deployment ended', function (): void {
    $server = StaticServer::factory()->create();
    $deployment = gameOpsBookStaticServer($server, gameOpsNamedSession($this->game, 'Rocket', 'Aqua'));

    $this->actingAs($this->admin)->from($this->base)->delete("{$this->base}/{$server->getKey()}")
        ->assertSessionHasErrors(['server' => 'This server is attached to Rocket vs Aqua and cannot be deleted.']);
    expect(StaticServer::withoutBrandScope()->whereKey($server->getKey())->exists())->toBeTrue();

    gameOpsDispatch(ReleaseDeployment::class, $deployment);

    $this->actingAs($this->admin)->delete("{$this->base}/{$server->getKey()}")->assertSessionHasNoErrors()->assertRedirect($this->base);
    expect(StaticServer::withoutBrandScope()->whereKey($server->getKey())->exists())->toBeFalse();
});

it('keeps a brand user to their own brand: a sibling brand\'s server is a 404 and not listed', function (): void {
    $sibling = Brand::factory()->create(['operator_id' => $this->brand->operator_id, 'slug' => 'static-servers-sibling']);
    $this->withBrand($sibling);
    Feature::for($sibling)->activate(app(ModuleGate::class)->featureName('game-ops'));
    $theirs = StaticServer::factory()->create(['name' => 'Sibling server']);
    $this->withBrand($this->brand);
    StaticServer::factory()->create(['name' => 'Home server']);
    $homeOnly = brandConsoleUser($this->brand, ['platform.access-admin', 'game-ops.manage-servers']);

    $this->actingAs($homeOnly)->get($this->base)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('servers.data', 1)
            ->where('servers.data.0.name', 'Home server')
            ->has('brands', 1));

    $this->app->forgetScopedInstances();
    $this->actingAs($homeOnly)->put("{$this->base}/{$theirs->getKey()}", gameOpsStaticServerInput()->toArray())->assertNotFound();
    $this->actingAs($homeOnly)->post("{$this->base}/{$theirs->getKey()}/toggle", ['enabled' => false])->assertNotFound();
    $this->actingAs($homeOnly)->delete("{$this->base}/{$theirs->getKey()}")->assertNotFound();
    $this->actingAs($homeOnly)->post($this->base, ['brand_id' => $sibling->getKey(), ...gameOpsStaticServerInput()->toArray()])->assertSessionHasErrors('brand_id');

    expect($theirs->refresh()->is_enabled)->toBeTrue();
});
