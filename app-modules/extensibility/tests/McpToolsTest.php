<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Konventix\Commerce\Models\Coupon;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Platform\Authorization\ActingClient;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0096 AP3/AP4: tool calls run the `/v1` endpoint's own controller, Data
 * classes and Actions as the person. Helper names are prefixed `mcpTools`.
 */
beforeEach(function (): void {
    RestrictMcpHost::flush();
});

/** @return array{0: Brand, 1: array<string, mixed>} brand and the decoded result of a tool call */
function mcpToolsCall(string $tool, array $arguments): array
{
    $result = mcpCall('tools/call', ['name' => $tool, 'arguments' => (object) $arguments])->assertOk()->json('result');

    return [$result['isError'], json_decode($result['content'][0]['text'], true)];
}

it('creates a coupon through the tool exactly as the endpoint would, and audits the person with the client', function (): void {
    [$operator, $user] = mcpPersonFor(['commerce.manage-coupons']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $body = ['name' => 'Early bird', 'kind' => 'percent', 'value' => '15.00', 'combinable' => true, 'startsAt' => now()->subDay()->toIso8601String(), 'endsAt' => null, 'minOrderGross' => null, 'maxUses' => 100, 'maxUsesPerPerson' => 1, 'maxUnitsPerOrder' => null, 'targets' => [], 'audiences' => []];

    app(ActingClient::class)->set('mcp', 'client-1');
    [$isError, $data] = mcpToolsCall('create_coupon', ['brand' => 'sxlan', ...$body]);

    expect($isError)->toBeFalse()->and($data['data']['name'])->toBe('Early bird');
    expect(Coupon::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(1);

    $audit = AuditLogEntry::query()->where('action', 'extensibility.mcp.tool-called')->sole();

    expect($audit->actor_user_id)->toBe((string) $user->getKey())
        ->and($audit->brand_id)->toBe((string) $brand->getKey())
        ->and($audit->context)->toMatchArray(['tool' => 'create_coupon', 'outcome' => 'ok', 'dry_run' => false, 'via' => 'mcp', 'via_id' => 'client-1']);
});

it('writes nothing for a person who lacks the capability, and says so without detail', function (): void {
    [$operator] = mcpPersonFor(['platform.view-brands']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    [$isError, $data] = mcpToolsCall('create_coupon', ['brand' => 'sxlan', 'name' => 'x', 'kind' => 'percent', 'value' => '5.00', 'combinable' => true, 'startsAt' => now()->toIso8601String(), 'targets' => [], 'audiences' => []]);

    expect($isError)->toBeTrue()->and($data['code'])->toBe('forbidden')
        ->and(Coupon::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(0)
        // The refused attempt is on record, with its outcome.
        ->and(AuditLogEntry::query()->where('action', 'extensibility.mcp.tool-called')->sole()->context)->toMatchArray(['tool' => 'create_coupon', 'outcome' => 'forbidden']);
});

it('runs a write dry: nothing is saved and the answer says so', function (): void {
    [$operator] = mcpPersonFor(['commerce.manage-coupons']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    [$isError, $data] = mcpToolsCall('create_coupon', ['brand' => 'sxlan', 'dryRun' => true, 'name' => 'Dry', 'kind' => 'percent', 'value' => '5.00', 'combinable' => true, 'startsAt' => now()->toIso8601String(), 'targets' => [], 'audiences' => []]);

    expect($isError)->toBeFalse()->and($data['dryRun'])->toBeTrue()
        ->and(Coupon::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(0);
});

it('acts once for a repeated idempotency key and refuses a changed body under it', function (): void {
    [$operator] = mcpPersonFor(['commerce.manage-coupons']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $args = ['brand' => 'sxlan', 'idempotencyKey' => 'k-1', 'name' => 'Once', 'kind' => 'percent', 'value' => '5.00', 'combinable' => true, 'startsAt' => now()->subHour()->toIso8601String(), 'targets' => [], 'audiences' => []];

    [, $first] = mcpToolsCall('create_coupon', $args);
    [, $second] = mcpToolsCall('create_coupon', $args);
    [$isError, $changed] = mcpToolsCall('create_coupon', [...$args, 'name' => 'Other']);

    expect($second['data']['id'])->toBe($first['data']['id'])
        ->and(Coupon::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(1)
        ->and($isError)->toBeTrue()->and($changed['code'])->toBe('idempotency_key_reused');
});

it('reports validation problems with the Data class messages', function (): void {
    [$operator] = mcpPersonFor(['commerce.manage-coupons']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    [$isError, $data] = mcpToolsCall('create_coupon', ['brand' => 'sxlan', 'name' => '']);

    expect($isError)->toBeTrue()->and($data['code'])->toBe('validation_failed')->and($data['errors'])->toHaveKey('name');
});

it('pages a list with nextCursor', function (): void {
    [$operator] = mcpPersonFor(['commerce.manage-coupons']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    Coupon::factory()->count(3)->create(['brand_id' => $brand->getKey()]);

    [, $page] = mcpToolsCall('list_coupons', ['brand' => 'sxlan', 'limit' => 2]);
    expect($page['data'])->toHaveCount(2)->and($page['nextCursor'])->toBeString()->and($page)->not->toHaveKey('links');

    [, $rest] = mcpToolsCall('list_coupons', ['brand' => 'sxlan', 'limit' => 2, 'cursor' => $page['nextCursor']]);
    expect($rest['data'])->toHaveCount(1)->and($rest['nextCursor'])->toBeNull();
});

it('does not reach a brand the person has no role in', function (): void {
    [$operator, $user] = mcpPersonFor([]);
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'mine']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other']);

    // A brand-scoped role on "mine" only.
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($mine->getKey());
    foreach (['platform.access-admin', 'commerce.manage-coupons'] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
    $role = Role::query()->create(['name' => 'Coupons', 'guard_name' => 'web', 'brand_id' => $mine->getKey()]);
    $role->givePermissionTo(['platform.access-admin', 'commerce.manage-coupons']);
    $user->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    expect(mcpToolsCall('list_coupons', ['brand' => 'mine'])[0])->toBeFalse();

    [$isError, $data] = mcpToolsCall('list_coupons', ['brand' => 'other']);
    expect($isError)->toBeTrue()->and($data['code'])->toBe('not_found');

    [, $brands] = mcpToolsCall('list_brands', []);
    expect(collect($brands['data'])->pluck('slug')->all())->toBe(['mine']);
});

it('rejects path arguments that could change the route', function (string $bad): void {
    [$operator] = mcpPersonFor(['commerce.manage-coupons']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    [$isError, $data] = mcpToolsCall('update_coupon', ['brand' => 'sxlan', 'coupon' => $bad, 'name' => 'x']);

    expect($isError)->toBeTrue()->and($data['code'])->toBeIn(['validation_failed', 'not_found']);
})->with(['../admin', 'a/b', 'a?x=1', 'a%2fb', '..', '']);

it('answers whoami with the person, the client and their roles', function (): void {
    [, $user] = mcpPersonFor(['platform.view-brands']);

    [$isError, $data] = mcpToolsCall('whoami', []);

    expect($isError)->toBeFalse()
        ->and($data['data']['client']['id'])->toBe('client-1')
        ->and($data['data']['person']['id'])->toBe((string) $user->getKey())
        ->and($data['data']['access'][0]['capabilities'])->toContain('platform.view-brands');
});

it('answers every read tool for a fully privileged person without an internal error', function (): void {
    [$operator] = mcpPersonFor([]);
    $all = PermissionModel::query()->pluck('name')->all();
    mcpPersonFor($all);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $ulid = (string) Str::ulid();
    $bad = [];

    foreach (app(McpToolRegistry::class)->all() as $spec) {
        $route = Route::getRoutes()->getByName($spec->route);

        if (! in_array('GET', $route->methods(), true)) {
            continue;
        }

        $arguments = [];
        foreach ($route->parameterNames() as $name) {
            $arguments[$name] = $name === 'brand' ? 'sxlan' : $ulid;
        }

        $result = mcpCall('tools/call', ['name' => $spec->name, 'arguments' => (object) $arguments])->assertOk()->json('result');
        $payload = json_decode($result['content'][0]['text'], true);

        if ($result['isError'] && in_array($payload['code'] ?? '', ['internal_error', 'unsupported_response', 'too_large', 'invalid_token'], true)) {
            $bad[] = $spec->name.': '.json_encode($payload);
        }
    }

    expect($bad)->toBe([]);
});

it('answers every writing tool for a fully privileged person with a clean refusal, never an internal error', function (): void {
    [$operator] = mcpPersonFor([]);
    mcpPersonFor(PermissionModel::query()->pluck('name')->all());
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $ulid = (string) Str::ulid();
    $bad = [];

    foreach (app(McpToolRegistry::class)->all() as $spec) {
        $route = Route::getRoutes()->getByName($spec->route);

        if (in_array('GET', $route->methods(), true)) {
            continue;
        }

        $arguments = [];
        foreach ($route->parameterNames() as $name) {
            $arguments[$name] = $name === 'brand' ? 'sxlan' : $ulid;
        }

        if (isset($route->defaults['dryRunSafe'])) {
            $arguments['dryRun'] = true;
        }

        $result = mcpCall('tools/call', ['name' => $spec->name, 'arguments' => (object) $arguments])->assertOk()->json('result');
        $payload = json_decode($result['content'][0]['text'], true);

        if ($result['isError'] && in_array($payload['code'] ?? '', ['internal_error', 'unsupported_response', 'too_large', 'invalid_token'], true)) {
            $bad[] = $spec->name.': '.json_encode($payload);
        }
    }

    expect($bad)->toBe([]);
});
