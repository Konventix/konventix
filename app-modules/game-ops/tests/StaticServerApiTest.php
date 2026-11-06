<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * The static server catalogue through the token API (#751): the console's list
 * and dialogs over the same Query and Actions. The passwords are write-only, so
 * most tests plant a value and search everything that could carry it. Helper
 * names are prefixed `serverApi`.
 */
const SERVER_API_RCON = 'planted-rcon-7f3a91';
const SERVER_API_JOIN = 'planted-join-c20e55';

/**
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand}
 */
function serverApiWorld(?array $permissions = null): array
{
    [$operator, , $secret] = apiTokenFor($permissions ?? ['game-ops.manage-servers']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    test()->activateModule('game-ops', $brand);

    return ['secret' => $secret, 'brand' => $brand];
}

/** @return array<string, mixed> */
function serverApiBody(array $overrides = []): array
{
    return ['name' => 'LAN 1', 'host' => '10.99.1.5', 'port' => 27015, 'rconPassword' => SERVER_API_RCON, 'serverPassword' => SERVER_API_JOIN, ...$overrides];
}

/** @return list<string> */
function serverApiAudited(): array
{
    return DB::table('audit_log_entries')->where('action', 'like', 'game-ops.server-%')->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();
}

/** Whether a planted value appears anywhere in the audit trail. */
function serverApiAuditHolds(string $needle): bool
{
    return DB::table('audit_log_entries')->get()->contains(fn (object $row): bool => str_contains(json_encode($row, JSON_THROW_ON_ERROR), $needle));
}

it('creates a server with its passwords, which never come back, and audits the token without them', function (): void {
    ['secret' => $secret, 'brand' => $brand] = serverApiWorld();

    $response = $this->postJson(apiUrl('brands/sxlan/servers'), serverApiBody(['notes' => 'Hall B']), apiHeaders($secret))
        ->assertCreated()
        ->assertJsonPath('data.name', 'LAN 1')
        ->assertJsonPath('data.rconPasswordSet', true)
        ->assertJsonPath('data.serverPasswordSet', true)
        ->assertJsonPath('data.isEnabled', true);
    $id = $response->json('data.id');

    expect($response->getContent())->not->toContain(SERVER_API_RCON)->not->toContain(SERVER_API_JOIN);

    $row = StaticServer::withoutBrandScope()->findOrFail($id);
    expect($row->brand_id)->toBe($brand->getKey())->and($row->secret('rcon_password'))->toBe(SERVER_API_RCON);

    $entry = DB::table('audit_log_entries')->where('action', 'game-ops.server-created')->sole();
    expect($entry->subject_id)->toBe($id)->and($entry->actor_type)->toBe('api_token')
        ->and(serverApiAuditHolds(SERVER_API_RCON))->toBeFalse()
        ->and(serverApiAuditHolds(SERVER_API_JOIN))->toBeFalse();

    foreach (['', "/{$id}"] as $path) {
        $read = $this->getJson(apiUrl('brands/sxlan/servers'.$path), apiHeaders($secret))->assertOk();
        expect($read->getContent())->not->toContain(SERVER_API_RCON)->not->toContain(SERVER_API_JOIN);
    }
});

it('lists by name and keeps a password a blank update does not send, but drops it when the address moves', function (): void {
    ['secret' => $secret] = serverApiWorld();
    $headers = apiHeaders($secret);
    $b = $this->postJson(apiUrl('brands/sxlan/servers'), serverApiBody(['name' => 'Beta']), $headers)->json('data.id');
    $a = $this->postJson(apiUrl('brands/sxlan/servers'), serverApiBody(['name' => 'Alpha', 'host' => '10.99.1.6']), $headers)->json('data.id');

    $this->getJson(apiUrl('brands/sxlan/servers'), $headers)->assertOk()
        ->assertJsonPath('meta.count', 2)->assertJsonPath('data.0.id', $a)->assertJsonPath('data.1.id', $b);

    $this->putJson(apiUrl("brands/sxlan/servers/{$b}"), ['name' => 'Beta 2', 'host' => '10.99.1.5', 'port' => 27015], $headers)
        ->assertOk()->assertJsonPath('data.name', 'Beta 2')->assertJsonPath('data.rconPasswordSet', true);
    expect(StaticServer::withoutBrandScope()->findOrFail($b)->secret('rcon_password'))->toBe(SERVER_API_RCON);

    $this->putJson(apiUrl("brands/sxlan/servers/{$b}"), ['name' => 'Beta 2', 'host' => '10.99.9.9', 'port' => 27015], $headers)
        ->assertOk()->assertJsonPath('data.rconPasswordSet', false)->assertJsonPath('data.serverPasswordSet', false);

    $this->putJson(apiUrl("brands/sxlan/servers/{$a}"), ['name' => 'Alpha', 'host' => '10.99.1.6', 'port' => 27015, 'clearServerPassword' => true], $headers)
        ->assertOk()->assertJsonPath('data.rconPasswordSet', true)->assertJsonPath('data.serverPasswordSet', false);

    expect(serverApiAudited())->toBe(['game-ops.server-created', 'game-ops.server-created', 'game-ops.server-updated', 'game-ops.server-updated', 'game-ops.server-updated'])
        ->and(serverApiAuditHolds(SERVER_API_RCON))->toBeFalse();
});

it('never echoes a password in a validation error or a name clash', function (): void {
    ['secret' => $secret] = serverApiWorld();
    $headers = apiHeaders($secret);
    $this->postJson(apiUrl('brands/sxlan/servers'), serverApiBody(), $headers)->assertCreated();

    $bad = $this->postJson(apiUrl('brands/sxlan/servers'), serverApiBody(['port' => 99999, 'host' => 'bad host', 'rconPassword' => str_repeat('x', 300).SERVER_API_RCON]), $headers)
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['port', 'host', 'rconPassword']);
    $clash = $this->postJson(apiUrl('brands/sxlan/servers'), serverApiBody(), $headers)->assertStatus(422)->assertJsonValidationErrors('name');

    expect($bad->getContent())->not->toContain(SERVER_API_RCON)->not->toContain(SERVER_API_JOIN)
        ->and($clash->getContent())->not->toContain(SERVER_API_RCON)->not->toContain(SERVER_API_JOIN)
        ->and(StaticServer::withoutBrandScope()->count())->toBe(1);
});

it('toggles a server, and deletes it unless a match holds it, without ever showing the password', function (): void {
    ['secret' => $secret] = serverApiWorld();
    $headers = apiHeaders($secret);
    $id = $this->postJson(apiUrl('brands/sxlan/servers'), serverApiBody(), $headers)->json('data.id');

    $this->postJson(apiUrl("brands/sxlan/servers/{$id}:toggle"), ['enabled' => false], $headers)->assertOk()->assertJsonPath('data.isEnabled', false);
    $this->postJson(apiUrl("brands/sxlan/servers/{$id}:toggle"), [], $headers)->assertStatus(422)->assertJsonValidationErrors('enabled');

    $session = MatchSession::factory()->provisioning()->create();
    Deployment::factory()->manual()->create(['match_session_id' => $session->getKey(), 'static_server_id' => $id, 'state' => DeploymentState::Ready]);

    $refused = $this->deleteJson(apiUrl("brands/sxlan/servers/{$id}"), [], $headers)->assertStatus(422);
    expect($refused->getContent())->not->toContain(SERVER_API_RCON)
        ->and(StaticServer::withoutBrandScope()->whereKey($id)->exists())->toBeTrue();

    Deployment::withoutGlobalScopes()->update(['state' => DeploymentState::Released]);
    $this->deleteJson(apiUrl("brands/sxlan/servers/{$id}"), [], $headers)->assertNoContent();

    expect(StaticServer::withoutBrandScope()->whereKey($id)->exists())->toBeFalse()
        ->and(serverApiAudited())->toBe(['game-ops.server-created', 'game-ops.server-disabled', 'game-ops.server-deleted'])
        ->and(serverApiAuditHolds(SERVER_API_RCON))->toBeFalse();
});

it('changes and records nothing on a dry run of each write', function (): void {
    ['secret' => $secret, 'brand' => $brand] = serverApiWorld();
    $headers = apiHeaders($secret);
    $server = StaticServer::factory()->create(['name' => 'Keep']);
    $before = DB::table('game_ops_static_servers')->orderBy('id')->get()->toArray();

    $this->postJson(apiUrl('brands/sxlan/servers?dryRun=true'), serverApiBody(['name' => 'Dry']), $headers)->assertCreated()->assertHeader('Konventix-Dry-Run', 'true');
    $this->putJson(apiUrl("brands/sxlan/servers/{$server->getKey()}?dryRun=true"), serverApiBody(['name' => 'Renamed']), $headers)->assertOk()->assertHeader('Konventix-Dry-Run', 'true');
    $this->postJson(apiUrl("brands/sxlan/servers/{$server->getKey()}:toggle?dryRun=true"), ['enabled' => false], $headers)->assertOk()->assertHeader('Konventix-Dry-Run', 'true');
    $this->deleteJson(apiUrl("brands/sxlan/servers/{$server->getKey()}?dryRun=true"), [], $headers)->assertNoContent()->assertHeader('Konventix-Dry-Run', 'true');

    expect(DB::table('game_ops_static_servers')->orderBy('id')->get()->toArray())->toEqual($before)
        ->and(serverApiAudited())->toBe([])
        ->and($brand->getKey())->not->toBeNull();
});

it('refuses every call without manage-servers', function (): void {
    ['secret' => $secret] = serverApiWorld(['game-ops.view-sessions', 'game-ops.operate-sessions']);
    $headers = apiHeaders($secret);
    $server = StaticServer::factory()->create();
    $path = "brands/sxlan/servers/{$server->getKey()}";

    $this->getJson(apiUrl('brands/sxlan/servers'), $headers)->assertForbidden();
    $this->getJson(apiUrl($path), $headers)->assertForbidden();
    $this->postJson(apiUrl('brands/sxlan/servers'), serverApiBody(), $headers)->assertForbidden();
    $this->putJson(apiUrl($path), serverApiBody(), $headers)->assertForbidden();
    $this->postJson(apiUrl("{$path}:toggle"), ['enabled' => false], $headers)->assertForbidden();
    $this->deleteJson(apiUrl($path), [], $headers)->assertForbidden();

    expect(StaticServer::withoutBrandScope()->count())->toBe(1)->and($server->fresh()->is_enabled)->toBeTrue()->and(serverApiAudited())->toBe([]);
});

it('cannot reach another brand\'s server and answers 403 for a brand with GameOps off', function (): void {
    ['secret' => $secret, 'brand' => $brand] = serverApiWorld();
    $headers = apiHeaders($secret);

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $this->activateModule('game-ops', $other);
    $foreign = StaticServer::factory()->create(['name' => 'Foreign']);
    app(BrandContext::class)->set($brand);

    $this->getJson(apiUrl('brands/sxlan/servers'), $headers)->assertOk()->assertJsonPath('meta.count', 0);
    $this->getJson(apiUrl("brands/sxlan/servers/{$foreign->getKey()}"), $headers)->assertNotFound();
    $this->putJson(apiUrl("brands/sxlan/servers/{$foreign->getKey()}"), serverApiBody(), $headers)->assertNotFound();
    $this->postJson(apiUrl("brands/sxlan/servers/{$foreign->getKey()}:toggle"), ['enabled' => false], $headers)->assertNotFound();
    $this->deleteJson(apiUrl("brands/sxlan/servers/{$foreign->getKey()}"), [], $headers)->assertNotFound();
    expect($foreign->fresh()->is_enabled)->toBeTrue();

    Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'off']);
    $this->getJson(apiUrl('brands/off/servers'), $headers)->assertForbidden();
    $this->postJson(apiUrl('brands/off/servers'), serverApiBody(), $headers)->assertForbidden();
});
