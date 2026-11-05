<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Extensibility\OAuth\ClientRegistrar;
use Konventix\Extensibility\OAuth\RedirectUriPolicy;
use Konventix\Identity\Actions\RevokeOtherSessions;
use Konventix\Identity\Actions\UpdateOwnPassword;
use Konventix\Identity\Events\UserCredentialsChanged;
use Konventix\Identity\Fortify\ResetUserPassword;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Laravel\Telescope\Telescope;
use Spatie\Permission\PermissionRegistrar;

/**
 * The security review of the MCP server (#651, ADR-0096 "Review round"): one
 * test per finding, each written to fail on the code as it was.
 */
beforeEach(function (): void {
    RestrictMcpHost::flush();
    RateLimiter::clear('api-auth-failures:127.0.0.1');
    mcpOAuthKeys();
});

const MCP_CB = 'http://127.0.0.1:8123/callback';

/** @return array{string, string, string} the consent page's props, the verifier and the client id */
function mcpAuthorizeQuery(string $clientId, array $extra = []): array
{
    [$verifier, $challenge] = mcpPkce();

    return [http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => MCP_CB, 'scope' => 'mcp:use', 'state' => 'st', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', ...$extra]), $verifier, $clientId];
}

/** Consents as $user and returns the code, the verifier and the client id. */
function mcpCode(User $user, ?string $clientId = null, array $extra = []): array
{
    $clientId ??= mcpRegister()->assertCreated()->json('client_id');
    [$query, $verifier] = mcpAuthorizeQuery($clientId, $extra);

    $page = test()->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query)->assertOk();
    $decision = test()->actingAs($user)->post('https://admin.mcp.test/oauth/mcp/authorize', ['nonce' => $page->viewData('page')['props']['nonce'], 'decision' => 'approve'], ['X-Inertia' => 'true']);
    parse_str((string) parse_url($decision->headers->get('X-Inertia-Location'), PHP_URL_QUERY), $params);

    return [$params['code'], $verifier, $clientId, $params];
}

function mcpExchange(string $code, string $verifier, string $clientId, array $extra = []): TestResponse
{
    return test()->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId, 'redirect_uri' => MCP_CB, 'code_verifier' => $verifier, ...$extra]);
}

function mcpRefresh(array $tokens, ?string $refresh = null): TestResponse
{
    return test()->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $refresh ?? $tokens['refresh'], 'client_id' => $tokens['client']]);
}

function mcpAuditActions(): array
{
    return DB::table('audit_log_entries')->pluck('action')->all();
}

/** A console person with exactly $permissions at operator scope (plus access to the console). */
function mcpHardeningUser(array $permissions): User
{
    $operator = instanceOperator();
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ([...$permissions, 'platform.access-admin'] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Hardening '.uniqid(), 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo([...$permissions, 'platform.access-admin']);
    $user = User::factory()->create();
    $user->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return $user;
}

// ---- 1: consent hides the redirect --------------------------------------------------------------

it('refuses an authorization request without redirect_uri instead of hiding where the code goes', function (): void {
    [, $user] = mcpOAuthWorld();
    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [$query] = mcpAuthorizeQuery($clientId);
    parse_str($query, $params);
    unset($params['redirect_uri']);

    $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.http_build_query($params))
        ->assertStatus(400)->assertInertia(fn ($page) => $page->has('error')->missing('redirectHost'));
});

// ---- 2: replay, lifetime, atomic refresh --------------------------------------------------------

it('ends the whole grant when an authorization code is redeemed a second time', function (): void {
    [, $user] = mcpOAuthWorld();
    [$code, $verifier, $clientId] = mcpCode($user);
    $first = mcpExchange($code, $verifier, $clientId)->assertOk();
    mcpAs($first->json('access_token'))->assertOk();

    mcpExchange($code, $verifier, $clientId)->assertStatus(400);

    mcpAs($first->json('access_token'))->assertUnauthorized();
    $this->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $first->json('refresh_token'), 'client_id' => $clientId])->assertStatus(400);
    expect(mcpAuditActions())->toContain('extensibility.mcp.grant-revoked');
});

it('ends the whole grant when a rotated refresh token is presented again, and leaves other clients alone', function (): void {
    [, $user] = mcpOAuthWorld();
    $a = mcpConnect($user);
    $other = mcpConnect($user);
    $rotated = mcpRefresh($a)->assertOk();

    mcpRefresh($a)->assertStatus(400);

    mcpAs($rotated->json('access_token'))->assertUnauthorized();
    mcpRefresh($a, $rotated->json('refresh_token'))->assertStatus(400);
    mcpAs($other['access'])->assertOk();
});

it('reads the refresh token for update inside a transaction, so two refreshes cannot both succeed', function (): void {
    [, $user] = mcpOAuthWorld();
    $tokens = mcpConnect($user);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    mcpRefresh($tokens)->assertOk();

    expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'oauth_refresh_tokens') && str_contains(strtolower($sql), 'for update')))->toBeTrue();
});

it('ends a grant after its absolute lifetime, however often it was refreshed', function (): void {
    [, $user] = mcpOAuthWorld();
    config(['extensibility.mcp.grant_lifetime_days' => 25]);
    $tokens = mcpConnect($user);

    $this->travel(10)->days();
    $tokens['refresh'] = mcpRefresh($tokens)->assertOk()->json('refresh_token');
    $this->travel(10)->days();
    $tokens['refresh'] = mcpRefresh($tokens)->assertOk()->json('refresh_token');
    $this->travel(10)->days();

    // Day 30: the refresh token itself is young, the grant is not.
    mcpRefresh($tokens)->assertStatus(400);
    expect(DB::table('oauth_access_tokens')->where('revoked', false)->count())->toBe(0)
        ->and(mcpAuditActions())->toContain('extensibility.mcp.grant-revoked');
});

it('hands the grant start from token to token, so refreshing cannot extend it', function (): void {
    [, $user] = mcpOAuthWorld();
    $tokens = mcpConnect($user);
    $start = DB::table('oauth_access_tokens')->value('grant_started_at');

    $this->travel(3)->days();
    mcpRefresh($tokens)->assertOk();

    expect(DB::table('oauth_access_tokens')->pluck('grant_started_at')->unique()->all())->toBe([$start]);
});

it('gives an authorization code the configured lifetime (auth_code_minutes is real)', function (): void {
    [, $user] = mcpOAuthWorld();
    config(['extensibility.mcp.auth_code_minutes' => 1]);
    [$code, $verifier, $clientId] = mcpCode($user);

    expect(now()->diffInSeconds(DB::table('oauth_auth_codes')->value('expires_at'), false))->toBeLessThanOrEqual(60);
    $this->travel(2)->minutes();

    mcpExchange($code, $verifier, $clientId)->assertStatus(400);
});

// ---- 3: client_id lockout ------------------------------------------------------------------------

it('does not let one address lock a client out for everyone by failing against it', function (): void {
    [, $user] = mcpOAuthWorld();
    config(['extensibility.mcp.token_failures_per_minute' => 3]);
    $tokens = mcpConnect($user);

    $attacker = fn () => $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'junk', 'client_id' => $tokens['client']]);

    foreach (range(1, 3) as $_) {
        $attacker()->assertStatus(400);
    }
    $attacker()->assertStatus(429);

    // The real client, from its own address, is not affected.
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh'], 'client_id' => $tokens['client']])->assertOk();
});

it('counts only failures against the per-client bucket', function (): void {
    [, $user] = mcpOAuthWorld();
    config(['extensibility.mcp.token_failures_per_minute' => 2]);
    $tokens = mcpConnect($user);

    foreach (range(1, 4) as $_) {
        $tokens['refresh'] = mcpRefresh($tokens)->assertOk()->json('refresh_token');
    }
});

it('reads the client id from the body only, as the library does, and refuses HTTP Basic credentials', function (): void {
    [, $user] = mcpOAuthWorld();
    $tokens = mcpConnect($user);
    $victim = mcpRegister()->assertCreated()->json('client_id');

    // The query names one client, the body none: the library would see no client; so must the controller.
    $this->postJson('https://mcp.mcp.test/oauth/token?client_id='.$victim, ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh']])->assertStatus(401);
    $this->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh'], 'client_id' => $tokens['client']], ['Authorization' => 'Basic '.base64_encode($victim.':')])->assertStatus(401);
});

// ---- 4: registration cap -------------------------------------------------------------------------

it('limits registration per operator on top of the per-address rate', function (): void {
    [$operator] = mcpOAuthWorld();
    config(['extensibility.mcp.registrations_per_hour' => 100, 'extensibility.mcp.registrations_per_hour_operator' => 3]);
    RateLimiter::clear('mcp-register-operator:'.$operator->getKey());

    foreach (range(1, 3) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$i])->postJson('https://mcp.mcp.test/oauth/register', ['redirect_uris' => [MCP_CB]])->assertCreated();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])->postJson('https://mcp.mcp.test/oauth/register', ['redirect_uris' => [MCP_CB]])->assertStatus(429);
});

it('makes room for a new registration when the unused ceiling is reached, instead of refusing everyone', function (): void {
    [$operator] = mcpOAuthWorld();
    $rows = [];

    foreach (range(1, ClientRegistrar::MAX_UNUSED) as $i) {
        $rows[] = ['id' => (string) Str::uuid(), 'operator_id' => $operator->getKey(), 'name' => 'filler '.$i, 'redirect_uris' => json_encode([MCP_CB]), 'grant_types' => json_encode(['authorization_code']), 'revoked' => false, 'created_at' => now()->subMinutes(ClientRegistrar::MAX_UNUSED - $i + 10), 'updated_at' => now()];
    }
    DB::table('oauth_clients')->insert($rows);
    $oldest = $rows[0]['id'];

    mcpRegister()->assertCreated();

    expect(McpClient::query()->count())->toBe(ClientRegistrar::MAX_UNUSED)
        ->and(McpClient::query()->whereKey($oldest)->exists())->toBeFalse();
});

it('never drops a client that has a token while making room', function (): void {
    [$operator, $user] = mcpOAuthWorld();
    $used = mcpConnect($user)['client'];
    DB::table('oauth_clients')->where('id', $used)->update(['created_at' => now()->subYear()]);
    $rows = [];

    foreach (range(1, ClientRegistrar::MAX_UNUSED) as $i) {
        $rows[] = ['id' => (string) Str::uuid(), 'operator_id' => $operator->getKey(), 'name' => 'filler', 'redirect_uris' => json_encode([MCP_CB]), 'grant_types' => json_encode(['authorization_code']), 'revoked' => false, 'created_at' => now()->subHour(), 'updated_at' => now()];
    }
    DB::table('oauth_clients')->insert($rows);

    mcpRegister()->assertCreated();

    expect(McpClient::query()->whereKey($used)->exists())->toBeTrue();
});

it('removes a registration that never got a token after a day, but not one mid-consent', function (): void {
    [, $user] = mcpOAuthWorld();
    $stale = mcpRegister()->assertCreated()->json('client_id');
    $consenting = mcpRegister()->assertCreated()->json('client_id');

    DB::table('oauth_clients')->update(['created_at' => now()->subHours(25)]);
    mcpCode($user, $consenting);
    $this->artisan('mcp:prune')->assertSuccessful();

    expect(McpClient::query()->whereKey($stale)->exists())->toBeFalse()
        ->and(McpClient::query()->whereKey($consenting)->exists())->toBeTrue();
});

// ---- 5: phishing surface -------------------------------------------------------------------------

it('shows the redirect host in punycode and flags an internationalised, mixed-script look-alike', function (): void {
    [, $user] = mcpOAuthWorld();
    $uri = "https://\u{0430}pple.com/cb";
    $clientId = mcpRegister(['redirect_uris' => [$uri]])->assertCreated()->json('client_id');
    [$query] = mcpAuthorizeQuery($clientId, ['redirect_uri' => $uri]);

    $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query)->assertOk()
        ->assertInertia(fn ($page) => $page->where('redirectHost', 'xn--pple-43d.com')->where('redirectInternational', true)->where('redirectMixesScripts', true)->where('redirectHostDisplay', "\u{0430}pple.com"));
});

it('does not flag a plain host, and flags a host this person has not approved before', function (): void {
    [, $user] = mcpOAuthWorld();
    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [$query] = mcpAuthorizeQuery($clientId);

    $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query)->assertOk()
        ->assertInertia(fn ($page) => $page->where('redirectInternational', false)->where('redirectMixesScripts', false)->where('redirectNewForYou', true)->where('client.nameMixesScripts', false));

    mcpConnect($user);
    $second = mcpRegister()->assertCreated()->json('client_id');
    [$query] = mcpAuthorizeQuery($second);

    $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query)->assertOk()
        ->assertInertia(fn ($page) => $page->where('redirectNewForYou', false));
});

it('flags a client name that mixes scripts', function (): void {
    [, $user] = mcpOAuthWorld();
    $clientId = mcpRegister(['client_name' => "Cl\u{0430}ude"])->assertCreated()->json('client_id');
    [$query] = mcpAuthorizeQuery($clientId);

    $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query)->assertOk()
        ->assertInertia(fn ($page) => $page->where('client.nameMixesScripts', true));
});

it('detects mixed scripts and international hosts', function (): void {
    expect(RedirectUriPolicy::mixesScripts('claude.ai'))->toBeFalse()
        ->and(RedirectUriPolicy::mixesScripts("\u{043f}\u{0440}\u{0438}\u{043c}\u{0435}\u{0440}.example"))->toBeFalse()
        ->and(RedirectUriPolicy::mixesScripts("g\u{043e}ogle.com"))->toBeTrue()
        ->and(RedirectUriPolicy::host("https://B\u{00fc}cher.example/cb"))->toBe('xn--bcher-kva.example')
        ->and(RedirectUriPolicy::isInternational('https://xn--bcher-kva.example/cb'))->toBeTrue()
        ->and(RedirectUriPolicy::isInternational('https://example.com/cb'))->toBeFalse();
});

it('asks an operator-level person to confirm their password before the consent screen', function (): void {
    [, $user] = mcpOAuthWorld();
    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [$query] = mcpAuthorizeQuery($clientId);
    $this->flushSession();

    $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query)->assertRedirect(route('password.confirm'));
    expect(session('url.intended'))->toContain('/oauth/mcp/authorize');

    $this->withSession(['auth.password_confirmed_at' => time()])->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query)->assertOk();
});

it('sends a person who signed in through console single sign-on, without a password, to sign in again at the provider', function (): void {
    [, $user] = mcpOAuthWorld();
    $user->forceFill(['password' => null])->save();
    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [$query] = mcpAuthorizeQuery($clientId);
    $this->flushSession();

    $this->withSession(['auth.console_oidc_at' => time() - 3600])->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query)
        ->assertRedirect(route('console-oidc.redirect', ['reauth' => 1]));
    $this->withSession(['auth.console_oidc_at' => time() - 10])->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query)->assertOk();
});

it('does not lock out a person with no way to confirm (no password, no single sign-on)', function (): void {
    [, $user] = mcpOAuthWorld();
    $user->forceFill(['password' => null])->save();
    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [$query] = mcpAuthorizeQuery($clientId);
    $this->flushSession();

    $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query)->assertOk();
});

it('does not ask a brand-level person for a confirmation', function (): void {
    [$operator] = mcpOAuthWorld();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($brand->getKey());
    $permission = PermissionModel::query()->firstOrCreate(['name' => 'platform.access-admin', 'guard_name' => 'web']);
    $role = Role::query()->create(['name' => 'Brand role', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    $role->givePermissionTo($permission);
    $user = User::factory()->create();
    $user->assignRole($role);
    $registrar->setPermissionsTeamId(null);
    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [$query] = mcpAuthorizeQuery($clientId);
    $this->flushSession();

    $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query)->assertOk();
});

it('refuses a decision whose sign-in confirmation has lapsed in the meantime', function (): void {
    [, $user] = mcpOAuthWorld();
    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [$query] = mcpAuthorizeQuery($clientId);
    $page = $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query)->assertOk();

    $this->travel(20)->minutes();
    $this->actingAs($user)->post('https://admin.mcp.test/oauth/mcp/authorize', ['nonce' => $page->viewData('page')['props']['nonce'], 'decision' => 'approve'])->assertStatus(400);
    expect(DB::table('oauth_auth_codes')->count())->toBe(0);
});

// ---- 6: audit ------------------------------------------------------------------------------------

it('records who registered, consented to and was issued what, without any token', function (): void {
    [, $user] = mcpOAuthWorld();
    mcpConnect($user);

    $rows = DB::table('audit_log_entries')->where('action', 'like', 'extensibility.mcp.%')->get();
    $actions = $rows->pluck('action')->all();

    expect($actions)->toContain('extensibility.mcp.client-registered', 'extensibility.mcp.consent-approved', 'extensibility.mcp.token-issued');

    $consent = $rows->firstWhere('action', 'extensibility.mcp.consent-approved');
    expect($consent->actor_id)->toBe((string) $user->getKey())
        ->and(json_decode((string) $consent->context, true))->toMatchArray(['client' => 'Claude Test', 'redirect_host' => '127.0.0.1'])
        ->and($rows->pluck('context')->implode(' '))->not->toContain('eyJ');
});

it('records a declined consent', function (): void {
    [, $user] = mcpOAuthWorld();
    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [$query] = mcpAuthorizeQuery($clientId);
    $page = $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query)->assertOk();

    $this->actingAs($user)->post('https://admin.mcp.test/oauth/mcp/authorize', ['nonce' => $page->viewData('page')['props']['nonce'], 'decision' => 'deny']);

    expect(mcpAuditActions())->toContain('extensibility.mcp.consent-denied')->not->toContain('extensibility.mcp.consent-approved');
});

it('records a read of personal data through an MCP tool: person, client, tool, no data', function (): void {
    [, $user] = mcpOAuthWorld(['platform.view-brands', 'identity.import-accounts']);
    $tokens = mcpConnect($user);

    mcpAs($tokens['access'], 'tools/call', ['name' => 'list_imported_accounts', 'arguments' => (object) ['brand' => 'x', 'source' => 'legacy-secret-source']])->assertOk();

    $entry = DB::table('audit_log_entries')->where('action', 'extensibility.mcp.personal-data-read')->first();
    expect($entry)->not->toBeNull()
        ->and($entry->actor_id)->toBe((string) $user->getKey())
        ->and($entry->context)->toContain('list_imported_accounts')->toContain($tokens['client'])->not->toContain('legacy-secret-source');
});

it('does not audit an ordinary read', function (): void {
    [, $user] = mcpOAuthWorld();
    $tokens = mcpConnect($user);

    mcpAs($tokens['access'], 'tools/call', ['name' => 'list_brands', 'arguments' => (object) []])->assertOk();

    expect(mcpAuditActions())->not->toContain('extensibility.mcp.personal-data-read');
});

// ---- L1: tool annotations ------------------------------------------------------------------------

it('marks upserts and imports destructive, because they may overwrite what exists', function (string $tool): void {
    mcpOAuthWorld();
    $specs = collect(app(McpToolRegistry::class)->all())->keyBy('name');

    expect($specs[$tool]->destructive)->toBeTrue();
})->with(['create_faq_entry', 'create_faq_category', 'create_policy', 'import_events', 'import_registration_types', 'import_accounts', 'grant_imported_consents', 'import_consents', 'import_registrations', 'import_orders', 'create_venue', 'create_resource_type', 'link_imported_account_social_identity']);

it('marks every state-changing tool whose summary says it updates as destructive', function (): void {
    foreach (app(McpToolRegistry::class)->all() as $spec) {
        if (str_contains(strtolower((string) $spec->title), 'or update') || str_starts_with($spec->name, 'import_')) {
            expect($spec->destructive)->toBeTrue($spec->name);
        }
    }
});

// ---- L3: revoke all ------------------------------------------------------------------------------

it('lets the operator end every connection at once, with an audit entry, leaving the clients usable', function (): void {
    mcpOAuthWorld();
    $admin = mcpHardeningUser(['extensibility.manage-mcp-clients']);
    $a = mcpConnect(mcpHardeningUser([]));
    $b = mcpConnect($admin);

    $this->actingAs($admin)->post('https://admin.mcp.test/admin/settings/mcp-clients/revoke-all')->assertRedirect();

    mcpAs($a['access'])->assertUnauthorized();
    mcpAs($b['access'])->assertUnauthorized();
    expect(mcpAuditActions())->toContain('extensibility.mcp.all-grants-revoked')
        ->and(McpClient::query()->where('revoked', true)->count())->toBe(0);
    mcpConnect($admin, $a['client']);
});

it('refuses revoke-all to someone without the permission', function (): void {
    mcpOAuthWorld();
    $nobody = mcpHardeningUser([]);
    $tokens = mcpConnect($nobody);

    $this->actingAs($nobody)->post('https://admin.mcp.test/admin/settings/mcp-clients/revoke-all')->assertForbidden();
    mcpAs($tokens['access'])->assertOk();
});

it('keeps stored grants alive across the switch, which is why revoke-all exists', function (): void {
    [$operator, $user] = mcpOAuthWorld();
    $tokens = mcpConnect($user);

    $operator->forceFill(['mcp_enabled' => false])->save();
    mcpAs($tokens['access'])->assertForbidden();
    $operator->forceFill(['mcp_enabled' => true])->save();

    mcpAs($tokens['access'])->assertOk();
});

// ---- L4: credential changes ----------------------------------------------------------------------

it('revokes the MCP grants when the password changes, is reset, or other sessions are ended', function (string $how): void {
    [, $user] = mcpOAuthWorld();
    $mine = mcpConnect($user);
    $theirs = mcpConnect(mcpHardeningUser([]));

    match ($how) {
        'changed' => app(ActionDispatcher::class)->as(Actor::fromPrincipal($user))->dispatch(UpdateOwnPassword::class, $user, 'A-new-Passw0rd!x'),
        'reset' => (new ResetUserPassword)->reset($user, ['password' => 'A-new-Passw0rd!x', 'password_confirmation' => 'A-new-Passw0rd!x']),
        'others' => app(ActionDispatcher::class)->as(Actor::fromPrincipal($user))->dispatch(RevokeOtherSessions::class, $user, 'current-session'),
        'event' => event(new UserCredentialsChanged((string) $user->getKey(), UserCredentialsChanged::PASSWORD_CHANGED, now()->toIso8601String())),
    };

    mcpAs($mine['access'])->assertUnauthorized();
    mcpRefresh($mine)->assertStatus(400);
    mcpAs($theirs['access'])->assertOk();
})->with(['changed', 'reset', 'others', 'event']);

// ---- L5: iss and resource ------------------------------------------------------------------------

it('returns the issuer with the code and with a refusal, and advertises it (RFC 9207)', function (): void {
    [, $user] = mcpOAuthWorld();
    [, , , $params] = mcpCode($user);

    expect($params['iss'])->toBe('https://mcp.mcp.test')->and($params['state'])->toBe('st');
    $this->getJson('https://mcp.mcp.test/.well-known/oauth-authorization-server')->assertJson(['authorization_response_iss_parameter_supported' => true, 'issuer' => 'https://mcp.mcp.test']);

    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [$query] = mcpAuthorizeQuery($clientId);
    $page = $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query);
    $denied = $this->actingAs($user)->post('https://admin.mcp.test/oauth/mcp/authorize', ['nonce' => $page->viewData('page')['props']['nonce'], 'decision' => 'deny'], ['X-Inertia' => 'true'])->headers->get('X-Inertia-Location');
    parse_str((string) parse_url($denied, PHP_URL_QUERY), $denial);

    expect($denial)->toMatchArray(['error' => 'access_denied', 'state' => 'st', 'iss' => 'https://mcp.mcp.test']);
});

it('refuses a token request for another resource and accepts this server', function (): void {
    [, $user] = mcpOAuthWorld();
    [$code, $verifier, $clientId] = mcpCode($user, null, ['resource' => 'https://mcp.mcp.test/mcp']);

    mcpExchange($code, $verifier, $clientId, ['resource' => 'https://other.example/mcp'])->assertStatus(400)->assertJson(['error' => 'invalid_target']);
    mcpExchange($code, $verifier, $clientId, ['resource' => ['https://mcp.mcp.test/mcp']])->assertStatus(400)->assertJson(['error' => 'invalid_target']);
    mcpExchange($code, $verifier, $clientId, ['resource' => 'https://mcp.mcp.test/mcp'])->assertOk();
});

// ---- L6: host before query -----------------------------------------------------------------------

it('answers a host that is nobody\'s MCP host from the cached set, without querying operators', function (): void {
    mcpOAuthWorld();
    $this->postJson('https://warm.example/oauth/token', [])->assertNotFound();

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $this->postJson('https://nobody.example/oauth/token', ['grant_type' => 'refresh_token'])->assertNotFound();

    expect(collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'mcp_host')))->toBeEmpty();
});

// ---- L8: malformed input -------------------------------------------------------------------------

it('answers a nested array in client metadata with a 400, not a 500', function (array $metadata): void {
    mcpOAuthWorld();

    mcpRegister($metadata)->assertStatus(400)->assertJson(['error' => 'invalid_client_metadata']);
})->with([
    'grant_types' => [['grant_types' => [[1]]]],
    'response_types' => [['response_types' => [['code']]]],
]);

it('answers array parameters on the consent page with an error page, not a 500', function (string $parameter): void {
    [, $user] = mcpOAuthWorld();
    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [$query] = mcpAuthorizeQuery($clientId);

    $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query.'&'.$parameter.'[]=x')->assertStatus(400)->assertInertia(fn ($page) => $page->has('error'));
    // ... also when the array REPLACES a required parameter.
    parse_str($query, $params);
    $params[$parameter] = ['x'];
    $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.http_build_query($params))->assertStatus(400);
})->with(['scope', 'redirect_uri', 'state', 'client_id', 'code_challenge', 'response_type']);

// ---- L9: Telescope -------------------------------------------------------------------------------

it('hides the OAuth credentials from Telescope', function (): void {
    if (! class_exists(Telescope::class)) {
        $this->markTestSkipped('Telescope is a dev dependency.');
    }

    expect(Telescope::$hiddenRequestParameters)->toContain('refresh_token', 'code', 'code_verifier', 'token');
});
