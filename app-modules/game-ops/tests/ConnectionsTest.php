<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Konventix\GameOps\Actions\SaveConnection;
use Konventix\GameOps\Data\ConnectionInput;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * The connections console (design §4.2, §11 "Connections", D-GOP-07): one
 * encrypted row per brand and kind (ADR-0028), secrets write-only — the
 * browser learns whether a secret is set, never what it is — and `http`
 * only for an in-cluster service or localhost (design §8.4).
 */
function connectionsTestSpawnpoint(array $overrides = []): array
{
    return [
        'baseUrl' => 'http://spawnpoint-api.cs2-dev.svc.cluster.local',
        'tokenUrl' => 'https://idp.example.org/application/o/token/',
        'clientId' => 'uGq5BGQNR6DRejYJo92Sxoz1zeEjW13rA2aqeSML',
        'username' => 'spawnpoint-konventix',
        'password' => 'app-password-1234567890',
        'webhookHmac' => 'hmac-secret-0987654321',
        ...$overrides,
    ];
}

it('answers 404 while no brand in scope runs GameOps and 403 without the capability', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = gameOpsConsoleOperator($brand);
    $catalogueOnly = brandConsoleUser($brand, ['platform.access-admin', 'game-ops.manage-catalogue']);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/game-ops/connections")->assertNotFound();

    $this->activateModule('game-ops', $brand);

    $this->actingAs($catalogueOnly)->get("http://{$operator->admin_host}/admin/game-ops/connections")->assertForbidden();
    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/game-ops/connections")->assertOk();
});

it('shows a card per brand and kind, with whether each secret is set and never the secret', function (): void {
    $brand = $this->withBrand();
    GameOpsConnection::factory()->spawnpoint()->create();
    [$operator, $admin] = gameOpsConsole($brand);

    $response = $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/game-ops/connections");

    $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/game-ops/connections/Index')
        ->where('brands.0.id', $brand->getKey())
        ->where('brands.0.cards.0.kind', 'spawnpoint')
        ->where('brands.0.cards.0.configured', true)
        ->where('brands.0.cards.0.clientId', 'test-client')
        ->where('brands.0.cards.0.passwordSet', true)
        ->where('brands.0.cards.0.webhookHmacSet', true)
        ->where('brands.0.cards.1.kind', 'tmt2')
        ->where('brands.0.cards.1.configured', false)
        ->where('brands.0.cards.1.tokenSet', false)
        ->missing('brands.0.cards.0.password')
        ->missing('brands.0.cards.0.webhookHmac'));

    // The whole response, page JSON included, never carries a secret.
    expect($response->getContent())->not->toContain('factory-app-password')
        ->and($response->getContent())->not->toContain('factory-hmac-secret');
});

it('saves a connection encrypted at rest, and a blank secret keeps the stored one', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = gameOpsConsole($brand);

    $this->actingAs($admin)
        ->put("http://{$operator->admin_host}/admin/game-ops/connections/{$brand->getKey()}/spawnpoint", connectionsTestSpawnpoint(['baseUrl' => 'http://spawnpoint-api.cs2-dev.svc.cluster.local/']))
        ->assertSessionHasNoErrors()
        ->assertRedirect("http://{$operator->admin_host}/admin/game-ops/connections");

    $connection = GameOpsConnection::withoutBrandScope()->forBrand((string) $brand->getKey())->where('kind', 'spawnpoint')->sole();

    expect($connection->base_url)->toBe('http://spawnpoint-api.cs2-dev.svc.cluster.local')
        ->and($connection->secret('password'))->toBe('app-password-1234567890')
        ->and($connection->secret('webhook_hmac'))->toBe('hmac-secret-0987654321')
        ->and($connection->secret('client_id'))->toBe('uGq5BGQNR6DRejYJo92Sxoz1zeEjW13rA2aqeSML')
        ->and((string) DB::table('game_ops_connections')->where('id', $connection->getKey())->value('secrets'))->not->toContain('app-password');

    $connection->forceFill(['last_tested_at' => now(), 'last_test_outcome' => 'ok'])->save();

    // Derivation: the form sends the secrets blank (the browser never had
    // them); the stored ones stay, the changed base URL resets the last test.
    $this->actingAs($admin)
        ->put("http://{$operator->admin_host}/admin/game-ops/connections/{$brand->getKey()}/spawnpoint", connectionsTestSpawnpoint([
            'baseUrl' => 'http://spawnpoint-api.cs2.svc.cluster.local',
            'password' => '',
            'webhookHmac' => null,
        ]))
        ->assertSessionHasNoErrors();

    $connection->refresh();

    expect($connection->secret('password'))->toBe('app-password-1234567890')
        ->and($connection->secret('webhook_hmac'))->toBe('hmac-secret-0987654321')
        ->and($connection->base_url)->toBe('http://spawnpoint-api.cs2.svc.cluster.local')
        ->and($connection->last_tested_at)->toBeNull()
        ->and($connection->last_test_outcome)->toBeNull()
        ->and($connection->toArray())->not->toHaveKey('secrets');
});

it('stores only the kind\'s own secrets', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = gameOpsConsole($brand);

    $this->actingAs($admin)
        ->put("http://{$operator->admin_host}/admin/game-ops/connections/{$brand->getKey()}/tmt2", [
            'baseUrl' => 'http://tmt2.cs2.svc.cluster.local:8080',
            'token' => 'tmt2-admin-token',
            'webhookBaseUrl' => 'http://konventix-web.konventix.svc.cluster.local:8000',
            'password' => 'not-a-tmt2-field',
        ])
        ->assertSessionHasNoErrors();

    $connection = GameOpsConnection::withoutBrandScope()->forBrand((string) $brand->getKey())->where('kind', 'tmt2')->sole();

    expect($connection->secrets)->toBe([
        'token' => 'tmt2-admin-token',
        'webhook_base_url' => 'http://konventix-web.konventix.svc.cluster.local:8000',
    ]);
});

it('accepts https everywhere and http only in the cluster or on localhost', function (string $url, bool $accepted): void {
    $brand = $this->withBrand();
    [$operator, $admin] = gameOpsConsole($brand);

    $response = $this->actingAs($admin)
        ->put("http://{$operator->admin_host}/admin/game-ops/connections/{$brand->getKey()}/spawnpoint", connectionsTestSpawnpoint(['baseUrl' => $url]));

    $accepted ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('baseUrl');
})->with([
    'public https' => ['https://spawnpoint.sxcs.de', true],
    'in-cluster http' => ['http://spawnpoint-api.cs2.svc.cluster.local', true],
    'Prism on localhost' => ['http://localhost:4010', true],
    'public http' => ['http://spawnpoint.sxcs.de', false],
    'no scheme' => ['spawnpoint-api.cs2.svc.cluster.local', false],
    'ftp' => ['ftp://spawnpoint.sxcs.de', false],
]);

it('never flashes a secret back into the session on a validation failure', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = gameOpsConsole($brand);

    $this->actingAs($admin)
        ->put("http://{$operator->admin_host}/admin/game-ops/connections/{$brand->getKey()}/spawnpoint", connectionsTestSpawnpoint(['baseUrl' => 'http://public.example']))
        ->assertSessionHasErrors('baseUrl');

    expect(session('_old_input', []))->not->toHaveKey('password')
        ->and(session('_old_input', []))->not->toHaveKey('webhookHmac');
});

it('answers 404 for a brand outside a brand user\'s scope and for an unknown kind', function (): void {
    $home = $this->withBrand();
    $other = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'gameops-connections-other']);
    $this->activateModule('game-ops', $other);
    [$operator] = gameOpsConsole($home);
    $scoped = brandConsoleUser($home, ['platform.access-admin', 'game-ops.manage-connections']);

    $this->actingAs($scoped)
        ->put("http://{$operator->admin_host}/admin/game-ops/connections/{$other->getKey()}/spawnpoint", connectionsTestSpawnpoint())
        ->assertNotFound();
    $this->actingAs($scoped)
        ->put("http://{$operator->admin_host}/admin/game-ops/connections/{$home->getKey()}/pelican", connectionsTestSpawnpoint())
        ->assertNotFound();

    expect(GameOpsConnection::withoutBrandScope()->count())->toBe(0);
});

it('keeps one row per brand and kind when saved twice', function (): void {
    $brand = $this->withBrand();
    $system = app(ActionDispatcher::class)->as(Actor::system('game-ops:test'));

    $system->dispatch(SaveConnection::class, (string) $brand->getKey(), ConnectionKind::Spawnpoint, ConnectionInput::from(connectionsTestSpawnpoint()));
    $system->dispatch(SaveConnection::class, (string) $brand->getKey(), ConnectionKind::Spawnpoint, ConnectionInput::from(connectionsTestSpawnpoint()));

    expect(GameOpsConnection::withoutBrandScope()->count())->toBe(1);
});

it('lists only the brands in scope that run GameOps, never another brand\'s connection', function (): void {
    $home = $this->withBrand();
    $this->activateModule('game-ops', $home);
    GameOpsConnection::factory()->spawnpoint()->create();

    // Same operator, GameOps off: visible to the console, but not listed.
    $off = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'gameops-connections-off']);
    $this->withBrand($off);
    GameOpsConnection::factory()->spawnpoint()->create(['secrets' => ['client_id' => 'off-brand-client']]);

    // Same operator, GameOps on, but outside the brand user's scope.
    $sibling = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'gameops-connections-sibling']);
    $this->withBrand($sibling);
    $this->activateModule('game-ops', $sibling);
    GameOpsConnection::factory()->spawnpoint()->create(['secrets' => ['client_id' => 'sibling-brand-client']]);

    // Another operator's brand.
    $foreign = Brand::factory()->for(Operator::factory()->create())->create();
    $this->withBrand($foreign);
    $this->activateModule('game-ops', $foreign);
    GameOpsConnection::factory()->spawnpoint()->create(['secrets' => ['client_id' => 'foreign-brand-client']]);

    $this->withBrand($home);
    [$operator, $admin] = gameOpsConsoleOperator($home);
    $scoped = brandConsoleUser($home, ['platform.access-admin', 'game-ops.manage-connections']);

    $operatorView = $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/game-ops/connections");
    $operatorView->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->has('brands', 2));
    expect($operatorView->getContent())->not->toContain('off-brand-client')
        ->and($operatorView->getContent())->not->toContain('foreign-brand-client');

    $scopedView = $this->actingAs($scoped)->get("http://{$operator->admin_host}/admin/game-ops/connections");
    $scopedView->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->has('brands', 1)
        ->where('brands.0.id', $home->getKey()));
    expect($scopedView->getContent())->not->toContain('sibling-brand-client')
        ->and($scopedView->getContent())->not->toContain('off-brand-client')
        ->and($scopedView->getContent())->not->toContain('foreign-brand-client');
});

it('refuses to write a connection for a brand with GameOps off, another operator\'s brand, or an unknown brand', function (): void {
    $home = $this->withBrand();
    $this->activateModule('game-ops', $home);

    $off = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'gameops-connections-write-off']);
    $foreign = Brand::factory()->for(Operator::factory()->create())->create();
    $this->activateModule('game-ops', $foreign);
    [$operator, $admin] = gameOpsConsoleOperator($home);

    foreach (['spawnpoint', 'tmt2'] as $kind) {
        // Visible, GameOps off: the "module not enabled" 404 (#420).
        $this->actingAs($admin)
            ->put("http://{$operator->admin_host}/admin/game-ops/connections/{$off->getKey()}/{$kind}", connectionsTestSpawnpoint())
            ->assertNotFound();
        // Outside the console's reach entirely.
        $this->actingAs($admin)
            ->put("http://{$operator->admin_host}/admin/game-ops/connections/{$foreign->getKey()}/{$kind}", connectionsTestSpawnpoint())
            ->assertNotFound();
        $this->actingAs($admin)
            ->put("http://{$operator->admin_host}/admin/game-ops/connections/01JZZZZZZZZZZZZZZZZZZZZZZZ/{$kind}", connectionsTestSpawnpoint())
            ->assertNotFound();
    }

    expect(GameOpsConnection::withoutBrandScope()->count())->toBe(0);
});
