<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Content\Enums\Permission as ContentPermission;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * Content's shared test helpers. Here rather than in a *Test.php because more
 * than one file calls them and, under `--parallel`, a worker loads only the
 * test files it was handed (.ai/rules/tests.md). Prefixed `content`: helper
 * names are process-global across modules (`contentOperator()` already lives
 * inside ContentAdminTest.php).
 */

/**
 * The operator that owns `$brand`, given an admin host and a user holding the
 * given capabilities on it, granted the way `permissions:sync` materialises
 * them. Content's own three capabilities are the default. `operators.admin_host`
 * is unique, so the host differs from every other module's.
 *
 * @param  list<string>|null  $permissions
 * @return array{0: Operator, 1: User}
 */
function contentConsoleOperator(Brand $brand, ?array $permissions = null, string $host = 'admin.contentauth.test'): array
{
    $permissions ??= ['platform.access-admin', ...array_map(static fn (ContentPermission $case): string => $case->value, ContentPermission::cases())];

    $operator = Operator::query()->findOrFail($brand->operator_id);
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Content Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

/**
 * Dispatches `$action` as a signed-in person who holds no capability and
 * asserts the whole refusal (ADR-0015 "Denials"): `AuthorizationDenied`, and
 * an audited `authorization.denied` carrying the Action's class and
 * capability with the person as actor.
 */
function contentAssertDenied(string $action, mixed ...$arguments): void
{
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
}
