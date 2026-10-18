<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Tests\Fixtures\Authorization\QueryFixture;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 for navigation (umbrella §4.3): an entry names the Query of its
 * target page and is shown when the signed-in person holds that Query's
 * capability. An entry without a `query` keeps its `permission` until 0.31.0.
 *
 * Helpers are prefixed `navigationQuery`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function navigationQueryUser(array $permissions): User
{
    $operator = instanceOperator();
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Navigation '.uniqid(), 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

/**
 * The labels an admin-area registry holding only the given entries shows.
 * `operatorLevel` entries skip the module-activation filter, so the probe
 * tests nothing but the capability filter.
 *
 * @return list<string>
 */
function navigationQueryLabels(NavigationItem ...$items): array
{
    $registry = new NavigationRegistry(app(ModuleGate::class));
    $registry->add(...$items);

    return $registry->visible(NavigationItem::AREA_ADMIN)->pluck('label')->all();
}

function navigationQueryProbe(string $label, ?string $query = null, ?string $permission = null): NavigationItem
{
    return new NavigationItem(
        module: 'platform',
        label: $label,
        url: '/admin/probe',
        permission: $permission,
        query: $query,
        area: NavigationItem::AREA_ADMIN,
        operatorLevel: true,
    );
}

it('shows an entry with a query when the person holds the query capability, and hides it otherwise', function (): void {
    $entry = navigationQueryProbe('Brands probe', query: QueryFixture::class);

    $this->actingAs(navigationQueryUser(['platform.view-brands']));
    expect(navigationQueryLabels($entry))->toBe(['Brands probe']);

    $this->actingAs(navigationQueryUser(['platform.manage-brands']));
    expect(navigationQueryLabels($entry))->toBe([]);
});

it('hides an entry with a query from nobody signed in', function (): void {
    expect(navigationQueryLabels(navigationQueryProbe('Brands probe', query: QueryFixture::class)))->toBe([]);
});

it('lets the query decide when an entry names both a query and a permission', function (): void {
    $this->actingAs(navigationQueryUser(['platform.view-brands']));

    expect(navigationQueryLabels(navigationQueryProbe('Both', query: QueryFixture::class, permission: 'platform.manage-brands')))->toBe(['Both']);
});

it('keeps checking the permission of an entry without a query', function (): void {
    $entry = navigationQueryProbe('Permission probe', permission: 'platform.manage-brands');

    $this->actingAs(navigationQueryUser(['platform.view-brands']));
    expect(navigationQueryLabels($entry))->toBe([]);

    $this->actingAs(navigationQueryUser(['platform.manage-brands']));
    expect(navigationQueryLabels($entry))->toBe(['Permission probe']);
});

it('shows an entry with neither a query nor a permission to any signed-in person', function (): void {
    $this->actingAs(navigationQueryUser([]));

    expect(navigationQueryLabels(navigationQueryProbe('Open probe')))->toBe(['Open probe']);
});
