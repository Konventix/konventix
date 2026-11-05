<?php

declare(strict_types=1);

use Konventix\Commerce\Models\Coupon;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Extensibility\Mcp\ToolCapabilities;
use Konventix\Identity\Models\User;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;
use Spatie\Permission\PermissionRegistrar;

/**
 * #667 / ADR-0096 amendment: `tools/list` shows a person the tools their roles
 * allow, and only that: a call is still authorized by its endpoint. Helper
 * names are prefixed `mcpList`.
 */
beforeEach(function (): void {
    RestrictMcpHost::flush();
});

/** @return list<string> */
function mcpListNames(): array
{
    return collect(mcpCall('tools/list')->assertOk()->json('result.tools'))->pluck('name')->sort()->values()->all();
}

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

it('lists every tool to an operator-level person holding every capability', function (): void {
    [$operator] = mcpPersonFor(mcpListAllCapabilities());
    mcpListModulesOn(Brand::factory()->create(['operator_id' => $operator->getKey()]));

    expect(mcpListNames())->toBe(collect(app(McpToolRegistry::class)->all())->keys()->sort()->values()->all());
});

it('lists far fewer tools to a person with a narrow role, and always the ones that need no capability', function (): void {
    [$operator] = mcpPersonFor(['faq.manage-entries']);
    mcpListModulesOn(Brand::factory()->create(['operator_id' => $operator->getKey()]));

    $names = mcpListNames();

    expect($names)->toContain('list_faq_entries', 'create_faq_entry', 'list_brands', 'whoami')
        ->not->toContain('create_coupon', 'import_orders', 'sync_roles')
        ->and(count($names))->toBeLessThan(10);
});

it('takes a removed role out of the very next list', function (): void {
    [$operator, $user] = mcpPersonFor(['faq.manage-entries']);
    mcpListModulesOn(Brand::factory()->create(['operator_id' => $operator->getKey()]));

    expect(mcpListNames())->toContain('create_faq_entry');

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $user->removeRole($user->roles()->first());
    $registrar->setPermissionsTeamId(null);

    // Without a role the person can do nothing, and is shown nothing.
    expect(mcpListNames())->toBe([]);
});

it('lists nothing to a person without any role, and every call of theirs is refused', function (): void {
    mcpPersonFor([]);

    expect(mcpListNames())->toBe([]);

    $result = mcpCall('tools/call', ['name' => 'list_brands', 'arguments' => (object) []])->assertOk()->json('result');
    expect($result['isError'])->toBeTrue()->and($result['content'][0]['text'])->toContain('forbidden');
});

it('still refuses a tool it did not list when it is called directly, and changes nothing', function (): void {
    [$operator] = mcpPersonFor(['faq.manage-entries']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    mcpListModulesOn($brand);

    expect(mcpListNames())->not->toContain('create_coupon');

    $result = mcpCall('tools/call', ['name' => 'create_coupon', 'arguments' => (object) ['brand' => 'sxlan', 'name' => 'x', 'kind' => 'percent', 'value' => '5.00', 'combinable' => true, 'startsAt' => now()->toIso8601String(), 'targets' => [], 'audiences' => []]])->assertOk()->json('result');

    // The endpoint's own answer, not "Tool not found": the filter never stands in for the check.
    expect($result['isError'])->toBeTrue()->and($result['content'][0]['text'])->toContain('forbidden')
        ->and(Coupon::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(0);
});

it('lists a tool to a brand-scoped person if any brand they can enter grants it', function (): void {
    [$operator, $user] = mcpPersonFor([]);
    $one = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'one']);
    $two = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'two']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'three']);
    mcpListModulesOn($one);
    mcpListModulesOn($two);

    mcpListBrandRole($user, $one, ['faq.manage-entries']);
    mcpListBrandRole($user, $two, ['commerce.manage-coupons']);

    expect(mcpListNames())->toContain('list_faq_entries', 'list_coupons', 'whoami', 'list_brands')
        ->not->toContain('import_orders', 'create_staffing_team');
});

it('does not give a brand-scoped person the capabilities of one brand on another brand\'s module', function (): void {
    [$operator, $user] = mcpPersonFor([]);
    $one = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'one']);
    $two = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'two']);

    mcpListModulesOn($one, []);
    mcpListModulesOn($two, ['faq']);
    mcpListBrandRole($user, $one, ['faq.manage-entries']);
    mcpListBrandRole($user, $two, ['commerce.manage-coupons']);

    // FAQ is off where the person may manage FAQ, and on only where they may not: nothing to show.
    expect(mcpListNames())->not->toContain('list_faq_entries')->toContain('list_coupons');
});

it('hides a module that is off for every brand and lists it while one brand runs it', function (): void {
    [$operator] = mcpPersonFor(['faq.manage-entries']);
    $one = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'one']);
    $two = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'two']);
    $feature = app(ModuleGate::class)->featureName('faq');
    mcpListModulesOn($one, ['faq']);
    mcpListModulesOn($two, ['faq']);

    Feature::for($one)->deactivate($feature);
    expect(mcpListNames())->toContain('list_faq_entries');

    Feature::for($two)->deactivate($feature);
    expect(mcpListNames())->not->toContain('list_faq_entries')->toContain('list_brands');
});

it('derives each tool\'s capabilities from its endpoint: Actions before Queries, any of them lists the tool', function (): void {
    $registry = app(McpToolRegistry::class);

    expect(ToolCapabilities::of($registry->find('create_coupon')))->toBe(['commerce.manage-coupons'])
        ->and(ToolCapabilities::of($registry->find('list_registration_types')))->toBe(['registration.view-registrations'])
        // CreateTeam is an Action; the roster Query it also reads is not a reason to list a write for a viewer.
        ->and(ToolCapabilities::of($registry->find('create_staffing_team')))->toBe(['staffing.manage-teams'])
        ->and(ToolCapabilities::of($registry->find('whoami')))->toBe([]);
});
