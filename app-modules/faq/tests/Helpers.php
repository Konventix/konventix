<?php

declare(strict_types=1);

use Konventix\Faq\Enums\Permission as FaqPermission;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * FAQ's shared test helpers. Here rather than in a *Test.php because more
 * than one file calls them, and under `--parallel` a worker loads only the
 * test files it was handed (.ai/rules/tests.md). Prefixed: helper names are
 * process-global across every module's tests.
 */

/**
 * The operator that owns `$brand`, given an admin host and a user holding
 * the given capabilities on it, granted the way `permissions:sync`
 * materialises them. The host is distinct from every other module's:
 * `operators.admin_host` is unique.
 *
 * @param  list<string>|null  $permissions
 * @return array{0: Operator, 1: User}
 */
function faqConsoleOperator(Brand $brand, ?array $permissions = null, string $host = 'admin.faq.test'): array
{
    $permissions ??= ['platform.access-admin', ...array_map(static fn (FaqPermission $case): string => $case->value, FaqPermission::cases())];

    $operator = Operator::query()->findOrFail($brand->operator_id);
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'FAQ Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}
