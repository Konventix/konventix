<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Spec §5.2: brand commerce settings leave the operator-only
     * `commerce.manage-settlement-account` for the brand-holdable
     * `commerce.manage-brand-settings`; every role that held the old one
     * keeps editing the repayment window. The permission row is created here
     * rather than waiting for `permissions:sync`, because the grant needs its
     * id now. Idempotent.
     */
    public function up(): void
    {
        $existing = DB::table('permissions')->where('name', 'commerce.manage-brand-settings')->where('guard_name', 'web')->value('id');
        $permissionId = $existing ?? (string) Str::ulid();

        if ($existing === null) {
            DB::table('permissions')->insert([
                'id' => $permissionId,
                'name' => 'commerce.manage-brand-settings',
                'guard_name' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $roleIds = DB::table('role_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('permissions.name', 'commerce.manage-settlement-account')
            ->distinct()
            ->pluck('role_has_permissions.role_id');

        DB::table('role_has_permissions')->insertOrIgnore($roleIds->map(static fn (mixed $roleId): array => [
            'permission_id' => $permissionId,
            'role_id' => $roleId,
        ])->all());

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Grants are data; rolling the schema back does not take them away.
    }
};
