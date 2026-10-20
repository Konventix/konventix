<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Role;

/**
 * #562 amendment 2 (R11): the migration grants the Sperrliste to every
 * Operator Admin role — untouched, customised, or the legacy unstamped one —
 * and to no brand role. Idempotent.
 */
function suppressionGrantHolds(Role $role): bool
{
    return DB::table('role_has_permissions')
        ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
        ->where('permissions.name', 'messaging.manage-suppression-list')
        ->where('role_has_permissions.role_id', $role->getKey())
        ->exists();
}

it('grants the suppression list to Operator Admin roles only, and can run twice', function (): void {
    $operatorRole = fn (string $host, array $attributes): Role => Role::query()->create([
        'guard_name' => 'web',
        'brand_id' => Operator::factory()->create(['admin_host' => $host])->getKey(),
        ...$attributes,
    ]);

    $untouched = $operatorRole('admin.grant-a.test', ['name' => 'Operator Admin', 'default_key' => 'platform.operator-admin']);
    $customised = $operatorRole('admin.grant-b.test', ['name' => 'Operator Admin', 'default_key' => 'platform.operator-admin']);
    $customised->forceFill(['customized_at' => now()])->save();
    $legacy = $operatorRole('admin.grant-c.test', ['name' => 'Operator Admin']);
    $other = $operatorRole('admin.grant-d.test', ['name' => 'Support desk']);
    $brandRole = Role::query()->create(['name' => 'Operator Admin', 'guard_name' => 'web', 'brand_id' => Brand::factory()->create()->getKey()]);
    DB::table('permissions')->where('name', 'messaging.manage-suppression-list')->delete();

    $migration = require base_path('app-modules/messaging/database/migrations/2026_10_27_100300_grant_manage_suppression_list_to_operator_admin.php');
    $migration->up();
    $migration->up();

    expect(suppressionGrantHolds($untouched))->toBeTrue()
        ->and(suppressionGrantHolds($customised))->toBeTrue()
        ->and(suppressionGrantHolds($legacy))->toBeTrue()
        ->and(suppressionGrantHolds($other))->toBeFalse()
        ->and(suppressionGrantHolds($brandRole))->toBeFalse()
        ->and(DB::table('permissions')->where('name', 'messaging.manage-suppression-list')->count())->toBe(1);
});
