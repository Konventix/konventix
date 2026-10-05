<?php

declare(strict_types=1);

use Konventix\GameOps\Data\GameInput;
use Konventix\GameOps\Enums\Permission as GameOpsPermission;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * GameOps' shared test helpers. Here rather than in a *Test.php because more
 * than one file calls them, and under `--parallel` a worker loads only the
 * test files it was handed (.ai/rules/tests.md). Prefixed `gameOps`: helper
 * names are process-global across every module's tests.
 *
 * Created once in slice 1 and only ever appended to: a redeclared name is a
 * fatal error in every worker.
 */

/**
 * The operator that owns `$brand`, given an admin host and an operator-level
 * console user holding the given capabilities — `sponsoringConsoleOperator()`'s
 * shape, with every GameOps capability as the default. The host is distinct
 * from every other module's: `operators.admin_host` is unique.
 *
 * @param  list<string>|null  $permissions
 * @return array{0: Operator, 1: User}
 */
function gameOpsConsoleOperator(Brand $brand, ?array $permissions = null, string $host = 'admin.game-ops.test'): array
{
    $permissions ??= ['platform.access-admin', ...array_map(static fn (GameOpsPermission $case): string => $case->value, GameOpsPermission::cases())];

    $operator = Operator::query()->findOrFail($brand->operator_id);
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    // One role per permission set, reused on a second call, so tests that
    // need two console users (an operator and a viewer) never trip the
    // role's unique index.
    sort($permissions);
    $role = Role::query()->firstOrCreate([
        'name' => 'GameOps Admin '.substr(md5(implode(',', $permissions)), 0, 8),
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->syncPermissions($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

/**
 * A valid game form — Counter-Strike 2 with a competitive and a wingman
 * mode — with any field overridden, or with `$modes` instead of the two.
 *
 * @param  array<string, mixed>  $overrides
 * @param  list<array<string, mixed>>|null  $modes
 */
function gameOpsGameInput(array $overrides = [], ?array $modes = null): GameInput
{
    return GameInput::from([
        'name' => 'Counter-Strike 2',
        'slug' => 'cs2',
        'engine' => 'cs2',
        'iconMediaId' => null,
        'isActive' => true,
        'modes' => $modes ?? [
            ['key' => 'competitive', 'name' => 'Competitive 5v5', 'teamSize' => 5, 'spawnpointTemplate' => 'cs2-competitive', 'ttlSeconds' => 7200, 'leadMinutes' => 10],
            ['key' => 'wingman', 'name' => 'Wingman 2v2', 'teamSize' => 2, 'spawnpointTemplate' => 'cs2-wingman', 'ttlSeconds' => 3600, 'leadMinutes' => 10],
        ],
        ...$overrides,
    ]);
}
