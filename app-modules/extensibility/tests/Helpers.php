<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Konventix\Extensibility\Http\Middleware\RestrictApiHost;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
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
