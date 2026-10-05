<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Jobs\AbortHandlerMatch;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Models\Brand;

/**
 * The desk's picker (spec B12): the manual-server dialog's "From catalogue".
 * The page receives the selectable servers (never a secret), the post carries
 * only the server's id, `AttachManualServer` copies the rest server-side.
 * Rows are created before the first admin-host request (.ai/rules/tests.md).
 */
beforeEach(function (): void {
    Queue::fake([ConfigureMatch::class, AbortHandlerMatch::class]);
    $this->brand = $this->withBrand();
    $this->game = Game::factory()->create(['name' => 'Counter-Strike 2']);
    $this->server = StaticServer::factory()->create(['name' => 'Hall A', 'game_id' => $this->game->getKey(), 'tv_port' => 27020]);
    [$this->operator, $this->desk] = gameOpsConsole($this->brand, ['platform.access-admin', 'game-ops.view-sessions', 'game-ops.operate-sessions']);
    $this->admin = "http://{$this->operator->admin_host}/admin";
});

it('hands the desk the selectable servers with who holds them, and never a password', function (): void {
    StaticServer::factory()->create(['name' => 'A any']);
    StaticServer::factory()->create(['name' => 'C other game', 'game_id' => Game::factory()->create()->getKey()]);
    StaticServer::factory()->disabled()->create(['name' => 'D disabled']);
    $busy = StaticServer::factory()->create(['name' => 'E busy', 'secrets' => ['server_password' => 'join-only']]);
    gameOpsBookStaticServer($busy, gameOpsNamedSession($this->game, 'Rocket', 'Aqua'));
    $session = gameOpsNamedSession($this->game);

    $response = $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$session->getKey()}");

    $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/game-ops/sessions/Show')
        ->where('can.manualServer', true)
        ->has('staticServers', 3)
        ->where('staticServers.0.name', 'A any')
        ->where('staticServers.0.address', '10.99.1.5:27015')
        ->where('staticServers.0.inUse', false)
        ->where('staticServers.0.hasRconPassword', true)
        ->where('staticServers.1.name', 'E busy')
        ->where('staticServers.1.inUse', true)
        ->where('staticServers.1.inUseBy', 'Rocket vs Aqua')
        ->where('staticServers.1.hasRconPassword', false)
        ->where('staticServers.2.name', 'Hall A')
        ->where('staticServers.2.gameName', 'Counter-Strike 2'));

    expect($response->getContent())->not->toContain('static-rcon-secret')
        ->and($response->getContent())->not->toContain('static-join-secret')
        ->and($response->getContent())->not->toContain('join-only');
});

it('shows a viewer the page with no picker and no manual-server button', function (): void {
    [, $viewer] = gameOpsConsoleOperator($this->brand, ['platform.access-admin', 'game-ops.view-sessions']);
    $session = gameOpsNamedSession($this->game);

    $this->actingAs($viewer)->get("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('can.manualServer', false)
            ->where('staticServers', []));

    $this->app->forgetScopedInstances();

    $this->actingAs($viewer)->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/manual-server", ['staticServerId' => (string) $this->server->getKey()])
        ->assertForbidden();
});

it('attaches a picked server from the id alone and never renders or flashes a password', function (): void {
    $session = gameOpsNamedSession($this->game);

    $this->actingAs($this->desk)
        ->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/manual-server", ['staticServerId' => (string) $this->server->getKey()])
        ->assertSessionHasNoErrors()
        ->assertRedirect("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    $deployment = Deployment::withoutBrandScope()->where('match_session_id', $session->getKey())->sole();

    expect($deployment->provider)->toBe(DeploymentProvider::Manual)
        ->and($deployment->state)->toBe(DeploymentState::Ready)
        ->and($deployment->static_server_id)->toBe((string) $this->server->getKey())
        ->and($deployment->host)->toBe('10.99.1.5')
        ->and($deployment->tv_port)->toBe(27020)
        ->and($deployment->manual_secrets)->toBe(['rcon_password' => 'static-rcon-secret', 'server_password' => 'static-join-secret']);
    Queue::assertPushed(ConfigureMatch::class);

    // Octane keeps scoped bindings between requests in one test.
    $this->app->forgetScopedInstances();

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertOk()
        ->assertDontSee('static-rcon-secret')
        ->assertDontSee('static-join-secret');
});

it('answers a double booking with the other match named on the dialog\'s field, and changes nothing', function (): void {
    gameOpsBookStaticServer($this->server, gameOpsNamedSession($this->game, 'Rocket', 'Aqua'));
    $session = gameOpsNamedSession($this->game);

    $this->actingAs($this->desk)
        ->from("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/manual-server", ['staticServerId' => (string) $this->server->getKey()])
        ->assertRedirect("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertSessionHasErrors(['staticServerId' => 'This server is in use by Rocket vs Aqua.']);

    expect(Deployment::withoutBrandScope()->where('match_session_id', $session->getKey())->count())->toBe(0);
    Queue::assertNotPushed(ConfigureMatch::class);
});

it('refuses a malformed id and still takes the typed fields when no id is sent', function (): void {
    $session = gameOpsNamedSession($this->game);

    $this->actingAs($this->desk)
        ->from("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/manual-server", ['staticServerId' => 'not-a-ulid'])
        ->assertSessionHasErrors('staticServerId');

    $this->actingAs($this->desk)
        ->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/manual-server", ['host' => '10.99.2.7', 'port' => 27016, 'rconPassword' => 'typed-rcon', 'serverPassword' => null])
        ->assertSessionHasNoErrors();

    $deployment = Deployment::withoutBrandScope()->where('match_session_id', $session->getKey())->sole();

    expect($deployment->host)->toBe('10.99.2.7')
        ->and($deployment->static_server_id)->toBeNull();
});

it('offers only the session\'s own brand\'s servers, and refuses another brand\'s id posted by hand', function (): void {
    $this->withBrand(Brand::factory()->create());
    $foreign = StaticServer::factory()->create(['name' => 'Z foreign', 'game_id' => $this->game->getKey()]);
    $this->withBrand($this->brand);
    $session = gameOpsNamedSession($this->game);

    $this->actingAs($this->desk)->get("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('staticServers', 1)
            ->where('staticServers.0.name', 'Hall A'));

    $this->app->forgetScopedInstances();

    $this->actingAs($this->desk)
        ->from("{$this->admin}/game-ops/sessions/{$session->getKey()}")
        ->post("{$this->admin}/game-ops/sessions/{$session->getKey()}/manual-server", ['staticServerId' => (string) $foreign->getKey()])
        ->assertSessionHasErrors('staticServerId');

    expect(Deployment::withoutBrandScope()->where('match_session_id', $session->getKey())->count())->toBe(0);
});
