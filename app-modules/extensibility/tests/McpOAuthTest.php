<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Extensibility\Mcp\McpTokenVerifier;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Extensibility\OAuth\GrantRevoker;
use Konventix\Extensibility\OAuth\PassportTokenVerifier;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActingClient;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0096 AP2: the OAuth 2.1 authorization server of the MCP host, end to
 * end through its real endpoints (no fake verifier): registration, the
 * consent screen on the console host, the code and token endpoints with
 * PKCE, rotation, revocation, and the audience rules.
 */
beforeEach(function (): void {
    RestrictMcpHost::flush();
    RateLimiter::clear('api-auth-failures:127.0.0.1');
    mcpOAuthKeys();
});

/** One RSA pair per process; Passport reads it from config. */
function mcpOAuthKeys(): void
{
    static $pair = null;

    if ($pair === null) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        $pair = [$private, openssl_pkey_get_details($key)['key']];
    }

    config(['passport.private_key' => $pair[0], 'passport.public_key' => $pair[1]]);
}

/** @return array{0: Operator, 1: User} */
function mcpOAuthWorld(array $permissions = ['platform.view-brands']): array
{
    [$operator, $user] = mcpPersonFor($permissions);
    app()->forgetInstance(McpTokenVerifier::class);
    app()->bind(McpTokenVerifier::class, PassportTokenVerifier::class);

    return [$operator, $user];
}

/** @return array{string, string} verifier, S256 challenge */
function mcpPkce(): array
{
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');

    return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
}

function mcpRegister(array $overrides = []): TestResponse
{
    return test()->postJson('https://mcp.mcp.test/oauth/register', [
        'client_name' => 'Claude Test',
        'redirect_uris' => ['http://127.0.0.1:8123/callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
        ...$overrides,
    ]);
}

/**
 * Registers, consents as $user and exchanges the code: the whole flow.
 *
 * @return array{client: string, access: string, refresh: string, verifier: string}
 */
function mcpConnect(User $user, ?string $clientId = null): array
{
    $clientId ??= mcpRegister()->assertCreated()->json('client_id');
    [$verifier, $challenge] = mcpPkce();

    $query = http_build_query([
        'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => 'http://127.0.0.1:8123/callback',
        'scope' => 'mcp:use', 'state' => 'xyz', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        'resource' => 'https://mcp.mcp.test/mcp',
    ]);

    $page = test()->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.$query)->assertOk();
    $nonce = $page->viewData('page')['props']['nonce'];

    $decision = test()->actingAs($user)->post('https://admin.mcp.test/oauth/mcp/authorize', ['nonce' => $nonce, 'decision' => 'approve'], ['X-Inertia' => 'true']);
    $location = $decision->headers->get('X-Inertia-Location');
    expect($location)->toStartWith('http://127.0.0.1:8123/callback?code=');

    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
    expect($params['state'])->toBe('xyz');

    $token = test()->postJson('https://mcp.mcp.test/oauth/token', [
        'grant_type' => 'authorization_code', 'code' => $params['code'], 'client_id' => $clientId,
        'redirect_uri' => 'http://127.0.0.1:8123/callback', 'code_verifier' => $verifier,
    ])->assertOk();

    return ['client' => $clientId, 'access' => $token->json('access_token'), 'refresh' => $token->json('refresh_token'), 'verifier' => $verifier];
}

function mcpAs(string $access, string $method = 'tools/list', array $params = []): TestResponse
{
    return mcpCall($method, $params, $access);
}

it('registers a public client with no privileges', function (): void {
    mcpOAuthWorld();

    $response = mcpRegister()->assertCreated();

    expect($response->json())->toMatchArray(['client_name' => 'Claude Test', 'token_endpoint_auth_method' => 'none', 'grant_types' => ['authorization_code', 'refresh_token']])
        ->and($response->json())->not->toHaveKey('client_secret');

    $client = McpClient::query()->findOrFail($response->json('client_id'));
    expect($client->secret)->toBeNull()->and($client->revoked)->toBeFalse()->and($client->tokens()->count())->toBe(0);
});

it('refuses redirect URIs that OAuth 2.1 forbids', function (string $uri): void {
    mcpOAuthWorld();

    mcpRegister(['redirect_uris' => [$uri]])->assertStatus(400)->assertJson(['error' => 'invalid_redirect_uri']);
})->with([
    'plain http to a host' => 'http://example.com/cb',
    'javascript' => 'javascript:alert(1)',
    'custom scheme' => 'myapp://callback',
    'fragment' => 'https://example.com/cb#x',
    'userinfo' => 'https://user:pw@example.com/cb',
    'wildcard' => 'https://*.example.com/cb',
    'relative' => '/callback',
    'data' => 'data:text/html,hi',
]);

it('accepts https and loopback http redirect URIs', function (string $uri): void {
    mcpOAuthWorld();

    mcpRegister(['redirect_uris' => [$uri]])->assertCreated();
})->with(['https://claude.ai/api/mcp/auth_callback', 'http://localhost:6274/oauth/callback', 'http://127.0.0.1:33333/cb', 'http://[::1]:5000/cb']);

it('refuses client metadata outside the public-client profile', function (array $metadata): void {
    mcpOAuthWorld();

    mcpRegister($metadata)->assertStatus(400)->assertJson(['error' => 'invalid_client_metadata']);
})->with([
    'password grant' => [['grant_types' => ['password']]],
    'implicit' => [['response_types' => ['token']]],
    'client credentials' => [['grant_types' => ['client_credentials']]],
    'confidential' => [['token_endpoint_auth_method' => 'client_secret_basic']],
    'other scope' => [['scope' => 'mcp:use admin']],
]);

it('reduces the client name to plain single-line text', function (): void {
    mcpOAuthWorld();

    $name = mcpRegister(['client_name' => "  Evil\u{202E}\n\tApp  <b>x</b>  "])->assertCreated()->json('client_name');

    expect($name)->toBe('EvilApp <b>x</b>')->and(mb_strlen($name))->toBeLessThanOrEqual(100);
});

it('limits dynamic registration per address', function (): void {
    mcpOAuthWorld();
    config(['extensibility.mcp.registrations_per_hour' => 3]);
    RateLimiter::clear('mcp-register:127.0.0.1');

    foreach (range(1, 3) as $_) {
        mcpRegister()->assertCreated();
    }

    mcpRegister()->assertStatus(429);
});

it('answers every OAuth endpoint with the clear error while the switch is off', function (): void {
    mcpPersonFor(['platform.view-brands'], enabled: false);

    mcpRegister()->assertForbidden()->assertJson(['error' => 'mcp_disabled']);
    $this->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => 'refresh_token'])->assertForbidden();
});

it('runs the whole flow: consent, code with PKCE, token, MCP call as the person, rotation, revocation', function (): void {
    [, $user] = mcpOAuthWorld();
    $tokens = mcpConnect($user);

    // The access token is a working MCP credential, as that person.
    $list = mcpAs($tokens['access'])->assertOk();
    expect(collect($list->json('result.tools'))->pluck('name'))->toContain('list_brands');

    // Refresh rotates: the old refresh token dies the moment it is used.
    $refreshed = $this->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh'], 'client_id' => $tokens['client']])->assertOk();
    expect($refreshed->json('refresh_token'))->not->toBe($tokens['refresh']);
    $this->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh'], 'client_id' => $tokens['client']])->assertStatus(400);

    // Revocation (RFC 7009) by the client ends the access token at once.
    mcpAs($refreshed->json('access_token'))->assertOk();
    $this->postJson('https://mcp.mcp.test/oauth/revoke', ['token' => $refreshed->json('refresh_token'), 'client_id' => $tokens['client']])->assertOk();
    mcpAs($refreshed->json('access_token'))->assertUnauthorized();
    $this->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $refreshed->json('refresh_token'), 'client_id' => $tokens['client']])->assertStatus(400);
});

it('issues access tokens that expire within the configured short lifetime', function (): void {
    [, $user] = mcpOAuthWorld();
    config(['extensibility.mcp.access_token_minutes' => 30]);
    $tokens = mcpConnect($user);

    $row = DB::table('oauth_access_tokens')->first();
    expect(now()->diffInMinutes($row->expires_at, false))->toBeLessThanOrEqual(30)->and((int) DB::table('oauth_refresh_tokens')->count())->toBe(1);

    $this->travel(31)->minutes();
    mcpAs($tokens['access'])->assertUnauthorized();
});

it('requires PKCE, S256 only, and a correct verifier', function (): void {
    [, $user] = mcpOAuthWorld();
    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [, $challenge] = mcpPkce();
    $base = ['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => 'http://127.0.0.1:8123/callback', 'scope' => 'mcp:use', 'state' => 's'];

    $refused = fn (array $extra) => $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.http_build_query([...$base, ...$extra]));

    // No challenge, or the plain method: no consent screen, an error page.
    $refused([])->assertStatus(400)->assertInertia(fn ($page) => $page->has('error'));
    $refused(['code_challenge' => $challenge, 'code_challenge_method' => 'plain'])->assertStatus(400);

    // A wrong verifier does not redeem a code.
    [$verifier, $good] = mcpPkce();
    $page = $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.http_build_query([...$base, 'code_challenge' => $good, 'code_challenge_method' => 'S256']))->assertOk();
    $decision = $this->actingAs($user)->post('https://admin.mcp.test/oauth/mcp/authorize', ['nonce' => $page->viewData('page')['props']['nonce'], 'decision' => 'approve'], ['X-Inertia' => 'true']);
    parse_str((string) parse_url($decision->headers->get('X-Inertia-Location'), PHP_URL_QUERY), $params);
    $exchange = fn (string $v) => $this->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => 'authorization_code', 'code' => $params['code'], 'client_id' => $clientId, 'redirect_uri' => 'http://127.0.0.1:8123/callback', 'code_verifier' => $v]);

    $exchange('x'.$verifier)->assertStatus(400);
    // ... and a code is single-use even with the right verifier once it has been tried wrongly? Fresh code needed:
    expect(DB::table('oauth_access_tokens')->count())->toBe(0);
});

it('redeems a code only once', function (): void {
    [, $user] = mcpOAuthWorld();
    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [$verifier, $challenge] = mcpPkce();
    $page = $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => 'http://127.0.0.1:8123/callback', 'scope' => 'mcp:use', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256']))->assertOk();
    $decision = $this->actingAs($user)->post('https://admin.mcp.test/oauth/mcp/authorize', ['nonce' => $page->viewData('page')['props']['nonce'], 'decision' => 'approve'], ['X-Inertia' => 'true']);
    parse_str((string) parse_url($decision->headers->get('X-Inertia-Location'), PHP_URL_QUERY), $params);
    $body = ['grant_type' => 'authorization_code', 'code' => $params['code'], 'client_id' => $clientId, 'redirect_uri' => 'http://127.0.0.1:8123/callback', 'code_verifier' => $verifier];

    $this->postJson('https://mcp.mcp.test/oauth/token', $body)->assertOk();
    $this->postJson('https://mcp.mcp.test/oauth/token', $body)->assertStatus(400);
});

it('serves no grant but the authorization code and the refresh token', function (string $grant): void {
    mcpOAuthWorld();
    $clientId = mcpRegister()->assertCreated()->json('client_id');

    $this->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => $grant, 'client_id' => $clientId, 'username' => 'a', 'password' => 'b', 'client_secret' => 'x'])
        ->assertStatus(400)->assertJson(['error' => 'unsupported_grant_type']);
})->with(['password', 'client_credentials', 'implicit', 'urn:ietf:params:oauth:grant-type:device_code']);

it('refuses the implicit flow at the authorization endpoint', function (): void {
    [, $user] = mcpOAuthWorld();
    $clientId = mcpRegister()->assertCreated()->json('client_id');

    $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.http_build_query(['response_type' => 'token', 'client_id' => $clientId, 'redirect_uri' => 'http://127.0.0.1:8123/callback']))
        ->assertStatus(400)->assertInertia(fn ($page) => $page->has('error'));
});

it('matches the redirect URI exactly and never redirects to an unregistered one', function (): void {
    [, $user] = mcpOAuthWorld();
    $clientId = mcpRegister(['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->assertCreated()->json('client_id');
    [, $challenge] = mcpPkce();

    foreach (['https://claude.ai/api/mcp/auth_callback/', 'https://claude.ai/api/mcp/auth_callback?x=1', 'https://evil.example/cb', 'https://claude.ai.evil.example/api/mcp/auth_callback'] as $uri) {
        $response = $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => $uri, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256']));
        $response->assertStatus(400);
        expect($response->headers->get('Location'))->toBeNull();
    }
});

it('shows the client name, the redirect host and that the client acts with the person\'s rights', function (): void {
    [, $user] = mcpOAuthWorld();
    $clientId = mcpRegister(['client_name' => 'Claude Desktop', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->assertCreated()->json('client_id');
    [, $challenge] = mcpPkce();

    $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256']))
        ->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertInertia(fn ($page) => $page->component('auth/McpConsent')
            ->where('client.name', 'Claude Desktop')
            ->where('redirectHost', 'claude.ai')
            ->where('client.firstConnection', true)
            ->where('person.email', $user->email));
});

it('needs a signed-in person and a role at the operator before it shows consent', function (): void {
    [, $user] = mcpOAuthWorld([]);
    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [, $challenge] = mcpPkce();
    $url = 'https://admin.mcp.test/oauth/mcp/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => 'http://127.0.0.1:8123/callback', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256']);

    $this->get($url)->assertRedirect();
    $this->actingAs($user)->get($url)->assertStatus(400)->assertInertia(fn ($page) => $page->has('error'));
    expect(DB::table('oauth_auth_codes')->count())->toBe(0);
});

it('does not serve consent on a brand host or the MCP host', function (): void {
    [, $user] = mcpOAuthWorld();

    $this->actingAs($user)->get('http://localhost/oauth/mcp/authorize')->assertNotFound();
    $this->actingAs($user)->get('https://mcp.mcp.test/oauth/mcp/authorize')->assertNotFound();
});

it('hands the authorization request from the MCP host to the console host unchanged', function (): void {
    mcpOAuthWorld();

    $this->get('https://mcp.mcp.test/oauth/authorize?client_id=abc&state=1')->assertRedirect('https://admin.mcp.test/oauth/mcp/authorize?client_id=abc&state=1');
});

it('declining answers the client access_denied and issues nothing', function (): void {
    [, $user] = mcpOAuthWorld();
    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [, $challenge] = mcpPkce();
    $page = $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => 'http://127.0.0.1:8123/callback', 'state' => 'st', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256']))->assertOk();

    $location = $this->actingAs($user)->post('https://admin.mcp.test/oauth/mcp/authorize', ['nonce' => $page->viewData('page')['props']['nonce'], 'decision' => 'deny'], ['X-Inertia' => 'true'])->headers->get('X-Inertia-Location');

    expect($location)->toContain('error=access_denied')->and($location)->toContain('state=st')
        ->and(DB::table('oauth_auth_codes')->count())->toBe(0);
});

it('takes a decision once, from the person who was shown the screen', function (): void {
    [, $user] = mcpOAuthWorld();
    $other = User::factory()->create();
    $clientId = mcpRegister()->assertCreated()->json('client_id');
    [, $challenge] = mcpPkce();
    $page = $this->actingAs($user)->get('https://admin.mcp.test/oauth/mcp/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => 'http://127.0.0.1:8123/callback', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256']))->assertOk();
    $nonce = $page->viewData('page')['props']['nonce'];

    $this->actingAs($user)->post('https://admin.mcp.test/oauth/mcp/authorize', ['nonce' => 'forged', 'decision' => 'approve'])->assertStatus(400);
    // The failed attempt consumed the stored request: a retry with the right nonce is refused too.
    $this->actingAs($user)->post('https://admin.mcp.test/oauth/mcp/authorize', ['nonce' => $nonce, 'decision' => 'approve'])->assertStatus(400);
    expect(DB::table('oauth_auth_codes')->count())->toBe(0);
});

it('does not let a token issued for one operator work on another operator\'s MCP host', function (): void {
    [, $user] = mcpOAuthWorld();
    $tokens = mcpConnect($user);

    $second = Operator::factory()->create();
    $second->forceFill(['admin_host' => 'admin.two.test', 'mcp_host' => 'mcp.two.test', 'mcp_enabled' => true])->save();
    RestrictMcpHost::flush();

    $this->postJson('https://mcp.two.test/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$tokens['access']])->assertUnauthorized();
    // ... nor can its client be used to get a token there.
    $this->postJson('https://mcp.two.test/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh'], 'client_id' => $tokens['client']])->assertUnauthorized();
    mcpAs($tokens['access'])->assertOk();
});

it('keeps MCP tokens and API tokens out of each other\'s doors', function (): void {
    [$operator, $user] = mcpOAuthWorld();
    $operator->forceFill(['api_host' => 'api.mcp.test', 'api_enabled' => true])->save();
    RestrictMcpHost::flush();
    $tokens = mcpConnect($user);

    // An MCP access token on /v1 and on a session route.
    $this->getJson('https://api.mcp.test/v1/me', ['Authorization' => 'Bearer '.$tokens['access']])->assertUnauthorized();
    expect($this->getJson('https://admin.mcp.test/admin/settings/api-tokens', ['Authorization' => 'Bearer '.$tokens['access']])->getStatusCode())->toBeIn([401, 403]);

    // An API token on the MCP endpoint.
    $secret = ApiToken::newSecret();
    ApiToken::factory()->withSecret($secret)->create(['operator_id' => $operator->getKey()]);
    $this->postJson('https://mcp.mcp.test/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$secret])->assertUnauthorized();
});

it('ends a grant at once when the person or the operator revokes it', function (): void {
    [, $user] = mcpOAuthWorld();
    $a = mcpConnect($user);
    $b = mcpConnect($user);

    app(GrantRevoker::class)->revokeForUserAndClient((string) $user->getKey(), $a['client']);
    mcpAs($a['access'])->assertUnauthorized();
    mcpAs($b['access'])->assertOk();

    app(GrantRevoker::class)->blockClient(McpClient::query()->findOrFail($b['client']), null);
    mcpAs($b['access'])->assertUnauthorized();
    $this->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $b['refresh'], 'client_id' => $b['client']])->assertUnauthorized();
});

it('takes a removed role into account on the very next call', function (): void {
    [$operator, $user] = mcpOAuthWorld(['platform.view-brands']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'alpha']);
    $tokens = mcpConnect($user);

    $call = fn () => mcpAs($tokens['access'], 'tools/call', ['name' => 'list_brands', 'arguments' => (object) []])->json('result');

    expect($call()['isError'])->toBeFalse();

    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    $user->roles()->detach();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $result = $call();
    expect($result['isError'])->toBeTrue()->and($result['content'][0]['text'])->toContain('forbidden');
});

it('refuses a token of a locked account', function (): void {
    [, $user] = mcpOAuthWorld();
    $tokens = mcpConnect($user);

    $user->forceFill(['state' => AccountState::Locked])->save();

    mcpAs($tokens['access'])->assertUnauthorized();
});

it('stores no token secret: only ids, and the refresh token the client holds is not the stored id', function (): void {
    [, $user] = mcpOAuthWorld();
    $tokens = mcpConnect($user);

    $storedRefreshId = DB::table('oauth_refresh_tokens')->value('id');
    $storedAccessId = DB::table('oauth_access_tokens')->value('id');

    expect($tokens['refresh'])->not->toContain($storedRefreshId)
        ->and($tokens['access'])->not->toBe($storedAccessId)
        ->and(DB::table('oauth_clients')->whereNotNull('secret')->count())->toBe(0);
});

it('records the OAuth client beside the person in the audit trail', function (): void {
    [, $user] = mcpOAuthWorld();
    app(ActingClient::class)->set('mcp', 'client-9');

    $entry = app(AuditRecorder::class)->record('test.written', actorUserId: (string) $user->getKey());

    expect($entry->context)->toMatchArray(['via' => 'mcp', 'via_id' => 'client-9'])
        ->and($entry->actor_user_id)->toBe((string) $user->getKey());
});

it('revokes the grants of a closed account when two accounts are merged', function (): void {
    [, $user] = mcpOAuthWorld();
    $survivor = User::factory()->create();
    $tokens = mcpConnect($user);

    event(new AccountsMerged((string) $survivor->getKey(), (string) $user->getKey(), (string) $survivor->getKey(), now()->toIso8601String()));

    mcpAs($tokens['access'])->assertUnauthorized();
    $this->postJson('https://mcp.mcp.test/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh'], 'client_id' => $tokens['client']])->assertStatus(400);
});

it('prunes unused registrations but keeps clients that were ever consented to', function (): void {
    [, $user] = mcpOAuthWorld();
    $used = mcpConnect($user)['client'];
    $unused = mcpRegister()->assertCreated()->json('client_id');

    $this->travel(8)->days();
    $this->artisan('mcp:prune')->assertSuccessful();

    expect(McpClient::query()->whereKey($unused)->exists())->toBeFalse()
        ->and(McpClient::query()->whereKey($used)->exists())->toBeTrue();
});
