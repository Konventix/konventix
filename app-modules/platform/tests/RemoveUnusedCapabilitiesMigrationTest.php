<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Permissions\PermissionCatalog;
use Spatie\Permission\PermissionRegistrar;

/**
 * #516 / step-5 R69: the fifteen capabilities nobody checks leave the
 * database with their grants, a role keeps every other grant, and a later
 * `permissions:sync` neither recreates them nor reports them as orphans.
 */
function removeUnusedCapabilitiesMigration(): object
{
    return require base_path('app-modules/platform/database/migrations/2026_10_26_100000_remove_unused_capabilities.php');
}

it('deletes the fifteen permissions and their grants and keeps every other grant', function (): void {
    $operator = instanceOperator();
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    $migration = removeUnusedCapabilitiesMigration();

    foreach ([...$migration::REMOVED, 'platform.access-admin'] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Holder '.uniqid(), 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo([...$migration::REMOVED, 'platform.access-admin']);

    $user = User::factory()->create();
    $user->givePermissionTo(['admission.scan-check-in', 'platform.access-admin']);

    $migration->up();
    $migration->up(); // idempotent: a second run, or a row already absent, is no failure

    expect(PermissionModel::query()->whereIn('name', $migration::REMOVED)->exists())->toBeFalse()
        ->and($role->fresh()->permissions->pluck('name')->all())->toBe(['platform.access-admin'])
        ->and(DB::table('role_has_permissions')->where('role_id', $role->getKey())->count())->toBe(1)
        ->and(DB::table('model_has_permissions')->where('model_id', $user->getKey())->count())->toBe(1);
});

it('leaves permissions:sync with nothing to recreate or report', function (): void {
    $migration = removeUnusedCapabilitiesMigration();

    $this->artisan('permissions:sync', ['--no-roles' => true])->assertSuccessful();
    $migration->up();

    $this->artisan('permissions:sync', ['--no-roles' => true])
        ->doesntExpectOutputToContain('Orphaned permission row')
        ->assertSuccessful();

    // #800 checks two of the fifteen again (the console's account page resets
    // two-factor and ends sessions), so the sync rightly brings those back;
    // every other removed name stays gone.
    $declaredAgain = array_values(array_intersect($migration::REMOVED, app(PermissionCatalog::class)->all()));
    sort($declaredAgain);

    expect($declaredAgain)->toBe(['identity.reset-user-two-factor', 'identity.revoke-user-sessions'])
        ->and(PermissionModel::query()->whereIn('name', array_diff($migration::REMOVED, $declaredAgain))->exists())->toBeFalse()
        ->and(PermissionModel::query()->whereIn('name', $declaredAgain)->count())->toBe(2);
});
