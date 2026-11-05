<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Extensibility\Gdpr\ExtensibilityGdprHandler;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0096 AP5: connected applications for the person, the operator's block,
 * and the person's data in the GDPR export and deletion. Uses the helpers of
 * McpOAuthTest (same directory, loaded by Pest).
 */
beforeEach(function (): void {
    RestrictMcpHost::flush();
    mcpOAuthKeys();
});

/** A console user (access-admin) with exactly $permissions at operator scope. */
function mcpAppsAdmin(array $permissions): User
{
    $operator = instanceOperator();
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ([...$permissions, 'platform.access-admin'] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Apps '.uniqid(), 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo([...$permissions, 'platform.access-admin']);
    $user = User::factory()->create();
    $user->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return $user;
}

it('lists only my own connected applications and ends one at once', function (): void {
    mcpOAuthWorld();
    $me = mcpAppsAdmin([]);
    $other = mcpAppsAdmin([]);
    $mine = mcpConnect($me);
    $theirs = mcpConnect($other);

    $this->actingAs($me)->get('https://admin.mcp.test/admin/settings/connected-apps')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/connected-apps/Index')->has('apps', 1)->where('apps.0.id', $mine['client'])->where('apps.0.name', 'Claude Test'));

    $this->actingAs($me)->delete('https://admin.mcp.test/admin/settings/connected-apps/'.$mine['client'])->assertRedirect();

    mcpAs($mine['access'])->assertUnauthorized();
    mcpAs($theirs['access'])->assertOk();
    expect(AuditLogEntry::query()->where('action', 'extensibility.mcp.grant-revoked')->count())->toBe(1);
});

it('does not let a person end somebody else\'s grant', function (): void {
    mcpOAuthWorld();
    $me = mcpAppsAdmin([]);
    $other = mcpAppsAdmin([]);
    $theirs = mcpConnect($other);

    $this->actingAs($me)->delete('https://admin.mcp.test/admin/settings/connected-apps/'.$theirs['client']);

    mcpAs($theirs['access'])->assertOk();
});

it('shows the operator every approved client and lets only the capability holder block one', function (): void {
    [, $user] = mcpOAuthWorld();
    $tokens = mcpConnect($user);
    $unconsented = mcpRegister()->json('client_id');
    $admin = mcpAppsAdmin(['extensibility.manage-mcp-clients']);
    $plain = mcpAppsAdmin([]);

    $this->actingAs($admin)->get('https://admin.mcp.test/admin/settings/mcp-clients')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('clients', 1)->where('clients.0.id', $tokens['client'])->where('clients.0.people', 1));

    $this->actingAs($plain)->get('https://admin.mcp.test/admin/settings/mcp-clients')->assertForbidden();
    $this->actingAs($plain)->post('https://admin.mcp.test/admin/settings/mcp-clients/'.$tokens['client'].'/block')->assertForbidden();
    mcpAs($tokens['access'])->assertOk();

    $this->actingAs($admin)->post('https://admin.mcp.test/admin/settings/mcp-clients/'.$tokens['client'].'/block')->assertRedirect();

    mcpAs($tokens['access'])->assertUnauthorized();
    $this->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh'], 'client_id' => $tokens['client']])->assertUnauthorized();
    expect(McpClient::query()->findOrFail($tokens['client'])->revoked)->toBeTrue()
        ->and(AuditLogEntry::query()->where('action', 'extensibility.mcp.client-blocked')->count())->toBe(1)
        ->and($unconsented)->toBeString();
});

it('blocks a client for everyone who connected it', function (): void {
    [, $first] = mcpOAuthWorld();
    $second = mcpAppsAdmin([]);
    $clientId = mcpRegister()->json('client_id');
    $a = mcpConnect($first, $clientId);
    $b = mcpConnect($second, $clientId);

    $admin = mcpAppsAdmin(['extensibility.manage-mcp-clients']);
    $this->actingAs($admin)->post('https://admin.mcp.test/admin/settings/mcp-clients/'.$clientId.'/block')->assertRedirect();

    mcpAs($a['access'])->assertUnauthorized();
    mcpAs($b['access'])->assertUnauthorized();
});

it('exports the connected applications without any token and deletes the grants with the account', function (): void {
    [, $user] = mcpOAuthWorld();
    $tokens = mcpConnect($user);
    $handler = new ExtensibilityGdprHandler;

    $export = $handler->exportFor(SubjectRef::forUser((string) $user->getKey()));

    expect($export['mcp_grants'])->toHaveCount(1)
        ->and($export['mcp_grants'][0])->toMatchArray(['application' => 'Claude Test', 'redirect_host' => '127.0.0.1', 'revoked' => false])
        ->and(json_encode($export))->not->toContain($tokens['access'])->not->toContain($tokens['refresh']);

    $handler->delete(SubjectRef::forUser((string) $user->getKey()), DeletionMode::Erase);

    expect(DB::table('oauth_access_tokens')->count())->toBe(0)
        ->and(DB::table('oauth_refresh_tokens')->count())->toBe(0)
        ->and(DB::table('oauth_auth_codes')->count())->toBe(0);
    mcpAs($tokens['access'])->assertUnauthorized();
});
