<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Spec §5.3: `commerce.manage-vouchers` (never used by any code) becomes
     * `commerce.manage-coupons` so the coupons step finds the right name.
     * The row is renamed in place, which keeps every grant. If
     * `permissions:sync` already created the new row, the old row's grants
     * are folded into it and the old row is removed. Nothing to do when the
     * old row does not exist. Idempotent.
     */
    public function up(): void
    {
        $old = DB::table('permissions')->where('name', 'commerce.manage-vouchers')->where('guard_name', 'web')->value('id');

        if ($old === null) {
            return;
        }

        $new = DB::table('permissions')->where('name', 'commerce.manage-coupons')->where('guard_name', 'web')->value('id');

        if ($new === null) {
            DB::table('permissions')->where('id', $old)->update([
                'name' => 'commerce.manage-coupons',
                'updated_at' => now(),
            ]);
        } else {
            $roleIds = DB::table('role_has_permissions')->where('permission_id', $old)->pluck('role_id');

            DB::table('role_has_permissions')->insertOrIgnore($roleIds->map(static fn (mixed $roleId): array => [
                'permission_id' => $new,
                'role_id' => $roleId,
            ])->all());

            DB::table('role_has_permissions')->where('permission_id', $old)->delete();
            DB::table('model_has_permissions')->where('permission_id', $old)->delete();
            DB::table('permissions')->where('id', $old)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Grants are data; rolling the schema back does not take them away.
    }
};
