<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Konventix\Extensibility\Http\Middleware\RestrictApiHost;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Extensibility\Mcp\McpPrincipal;
use Konventix\Extensibility\Mcp\McpTokenVerifier;
use Konventix\Extensibility\Mcp\ToolCapabilities;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Extensibility\OAuth\PassportTokenVerifier;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * An operator with an API host and a token holding exactly $permissions.
 *
 * @param  list<string>  $permissions
 * @param  array<string, mixed>  $tokenAttributes
 * @return array{0: Operator, 1: ApiToken, 2: string} operator, token, plain secret
 */
function apiTokenFor(array $permissions, array $tokenAttributes = []): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.api.test', 'api_host' => 'api.api.test', 'api_enabled' => true])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'API '.uniqid(), 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);

    $secret = ApiToken::newSecret();
    $token = ApiToken::factory()->withSecret($secret)->create(['operator_id' => $operator->getKey(), ...$tokenAttributes]);
    $token->assignRole($role);

    $registrar->setPermissionsTeamId(null);
    RestrictApiHost::flush();

    // Every /v1 answer of this test is checked against openapi.json (shape drift guard).
    app('events')->listen(RequestHandled::class, function (RequestHandled $handled): void {
        $route = $handled->request->route();

        if ($route !== null && str_starts_with((string) $route->getName(), 'api.v1.') && ! $handled->response instanceof BinaryFileResponse) {
            assertMatchesOpenApi($handled->request->method(), '/'.substr($route->uri(), 3), $handled->response->getStatusCode(), json_decode((string) $handled->response->getContent(), true));
        }
    });

    return [$operator, $token, $secret];
}

/**
 * @return array<string, string>
 */
function apiHeaders(string $secret): array
{
    return ['Authorization' => 'Bearer '.$secret, 'Accept' => 'application/json'];
}

function apiUrl(string $path): string
{
    return 'https://api.api.test/v1/'.ltrim($path, '/');
}

/**
 * Asserts a real /v1 answer has the shape docs/api/openapi.json declares for
 * it: the schema for the actual status is resolved ($ref followed), and the keys
 * of `data` (of every item for a list) equal the declared property keys — an
 * exact set, nested objects not inspected. Batch items (BatchItemResult) may
 * omit optional keys. Free-form objects and answers the spec does not describe
 * as JSON are skipped. `$path` is the OpenAPI path template, e.g.
 * `/brands/{brand}/quotas`.
 *
 * `apiTokenFor()` also arms this for every /v1 answer of the test.
 */
function expectMatchesOpenApi(TestResponse $response, string $method, string $path): void
{
    assertMatchesOpenApi($method, $path, $response->getStatusCode(), json_decode((string) $response->getContent(), true));
}

/**
 * @param  mixed  $json  the decoded body
 */
function assertMatchesOpenApi(string $method, string $path, int $status, mixed $json): void
{
    static $document = null;
    $document ??= json_decode((string) file_get_contents(base_path('docs/api/openapi.json')), true, 512, JSON_THROW_ON_ERROR);

    $resolve = function (array $schema) use ($document): array {
        while (isset($schema['$ref'])) {
            $schema = $document['components']['schemas'][basename($schema['$ref'])];
        }

        return $schema;
    };

    $operation = $document['paths'][$path][strtolower($method)] ?? null;
    expect($operation)->not->toBeNull("$method $path is not in openapi.json");

    $schema = $operation['responses'][(string) $status]['content']['application/json']['schema'] ?? null;

    if ($schema === null || ! is_array($json)) {
        return;
    }

    $schema = $resolve($schema);
    $label = "$method $path ($status)";

    // A free-form object (a stored document) declares nothing to compare.
    if (! isset($schema['properties'])) {
        return;
    }

    // Keys beside `data` (`outstanding`, `meta`, `links`) must be declared too.
    expect(array_diff(array_keys($json), array_keys($schema['properties'] ?? [])))->toBe([], "$label: undeclared top-level keys");

    if (! isset($schema['properties']['data'], $json['data']) || ! is_array($json['data'])) {
        return;
    }

    $dataSchema = $resolve($schema['properties']['data']);
    $isBatch = ($schema['properties']['data']['items']['$ref'] ?? '') === '#/components/schemas/BatchItemResult';
    $items = ($dataSchema['type'] ?? null) === 'array' ? $json['data'] : [$json['data']];
    $itemSchema = ($dataSchema['type'] ?? null) === 'array' ? $resolve($dataSchema['items'] ?? []) : $dataSchema;

    $declared = array_keys($itemSchema['properties'] ?? []);

    if ($declared === []) {
        return;
    }

    foreach ($items as $item) {
        if (! is_array($item) || array_is_list($item)) {
            continue;
        }

        $keys = array_keys($item);

        if ($isBatch) {
            expect(array_diff($keys, $declared))->toBe([], "$label: undeclared item keys")
                ->and(array_diff($itemSchema['required'] ?? [], $keys))->toBe([], "$label: missing required item keys");

            continue;
        }

        sort($keys);
        $expected = $declared;
        sort($expected);
        expect($keys)->toBe($expected, "$label: data keys differ from the declared properties");
    }
}

/**
 * Dispatches `$action` as a signed-in person who holds no capability and
 * asserts the whole refusal (ADR-0015 "Denials"): `AuthorizationDenied`, an
 * audited `authorization.denied` carrying the Action's class and capability
 * with the person as actor, and the `authorization.denied` log record.
 */
function extensibilityAssertDenied(string $action, mixed ...$arguments): void
{
    Log::spy();
    $user = User::factory()->create();
    test()->actingAs($user);

    expect(fn () => app(ActionDispatcher::class)->dispatch($action, ...$arguments))->toThrow(AuthorizationDenied::class);

    $audit = DB::table('audit_log_entries')
        ->where('action', 'authorization.denied')
        ->where('actor_id', (string) $user->getKey())
        ->get()
        ->first(fn (object $row): bool => (json_decode((string) $row->context, true)['action'] ?? null) === $action);

    expect($audit)->not->toBeNull()
        ->and($audit->actor_type)->toBe('user')
        ->and(json_decode((string) $audit->context, true)['capability'])->toBe($action::capability()->value);

    assertAuthorizationDeniedLogged($action);
}

/**
 * An operator with an MCP host and the switch ON, and a person holding
 * exactly $permissions at operator scope (ADR-0096 tests). The token verifier
 * is replaced by one that accepts the literal bearer `valid` as that person
 * through client `client-1`; any other token is refused.
 *
 * @param  list<string>  $permissions
 * @return array{0: Operator, 1: User}
 */
function mcpPersonFor(array $permissions, bool $enabled = true): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.mcp.test', 'mcp_host' => 'mcp.mcp.test', 'mcp_enabled' => $enabled])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $user = User::factory()->create();

    if ($permissions !== []) {
        $role = Role::query()->create(['name' => 'MCP '.uniqid(), 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
        $role->givePermissionTo($permissions);
        $user->assignRole($role);
    }

    $registrar->setPermissionsTeamId(null);
    RestrictMcpHost::flush();

    app()->instance(McpTokenVerifier::class, new class($user) implements McpTokenVerifier
    {
        public function __construct(private readonly User $user) {}

        public function verify(Request $request, Operator $operator): ?McpPrincipal
        {
            return $request->bearerToken() === 'valid'
                ? new McpPrincipal($this->user, 'client-1', 'Test client', 'token-1')
                : null;
        }
    });

    return [$operator, $user];
}

/**
 * One JSON-RPC call to the MCP endpoint as the person of mcpPersonFor().
 *
 * @param  array<string, mixed>  $params
 */
function mcpCall(string $method, array $params = [], string $token = 'valid'): TestResponse
{
    return test()->postJson('https://mcp.mcp.test/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json, text/event-stream',
    ]);
}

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

    // The consent screen asks an operator-level person for a fresh sign-in confirmation; these tests are past it.
    test()->withSession(['auth.password_confirmed_at' => time()]);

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

/**
 * Shared by McpToolListTest and McpToolListSizeTest (a function declared in a *Test.php exists only in
 * the worker that loaded it, tests.md).
 */
/** @return list<string> every permission some tool asks for */
function mcpListAllCapabilities(): array
{
    return collect(app(McpToolRegistry::class)->all())
        ->flatMap(fn ($spec): array => ToolCapabilities::of($spec))
        ->unique()->values()->all();
}

/**
 * Modules start switched off for a brand: switch the given ones on for it (all gateable ones by default).
 *
 * @param  list<string>|null  $modules
 */
function mcpListModulesOn(Brand $brand, ?array $modules = null): void
{
    $gate = app(ModuleGate::class);

    foreach ($modules ?? $gate->gateableModuleNames() as $module) {
        Feature::for($brand)->activate($gate->featureName($module));
    }
}

/** A role at one brand (with console entry) for a user. */
function mcpListBrandRole(User $user, Brand $brand, array $permissions): Role
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($brand->getKey());

    foreach (['platform.access-admin', ...$permissions] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Brand '.uniqid(), 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    $role->givePermissionTo(['platform.access-admin', ...$permissions]);
    $user->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return $role;
}
