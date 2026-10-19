<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Helpers that more than one file of this module's suite calls. Pest loads
 * every module's tests/Helpers.php from tests/Pest.php, so they exist in
 * every worker of a parallel run — a function declared inside a *Test.php
 * file exists only in the process that happened to load that file, and the
 * names stay process-global across all modules (.ai/rules/tests.md).
 */
function complianceOperator(array $permissions = [
    'platform.access-admin',
    'compliance.view-policies',
    'compliance.manage-policies',
    'compliance.publish-policy',
]): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.compliance.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Operator Admin',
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
 * Dispatches `$action` as a freshly signed-in person and asserts the whole
 * refusal (ADR-0015 "Denials"): `AuthorizationDenied`, the audited
 * `authorization.denied` row with the Action's class and capability and the
 * person as actor, and the WARNING log record.
 */
function complianceAssertDenied(string $action, mixed ...$arguments): void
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
