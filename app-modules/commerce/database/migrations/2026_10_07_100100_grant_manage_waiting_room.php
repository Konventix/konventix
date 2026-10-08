<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Spec §5.2: waiting-room settings leave `commerce.manage-products` for
     * `commerce.manage-waiting-room`; every role that held `manage-products`
     * keeps tuning the queue. The permission row is created here rather than
     * waiting for `permissions:sync`, because the grant needs its id now.
     * Idempotent.
     */
    public function up(): void
    {
        $existing = DB::table('permissions')->where('name', 'commerce.manage-waiting-room')->where('guard_name', 'web')->value('id');
        $permissionId = $existing ?? (string) Str::ulid();

        if ($existing === null) {
            DB::table('permissions')->insert([
                'id' => $permissionId,
                'name' => 'commerce.manage-waiting-room',
                'guard_name' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $roleIds = DB::table('role_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('permissions.name', 'commerce.manage-products')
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
