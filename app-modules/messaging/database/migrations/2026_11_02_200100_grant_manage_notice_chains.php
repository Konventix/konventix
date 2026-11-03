<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * #649 AP3 (D-NTF-01): the notice chains page takes over from Support's
     * escalation page, so whoever configures the escalation today keeps
     * configuring it. `messaging.manage-notice-chains` is granted to every
     * role that holds `support.manage-escalation` — the seeded Operator Admin
     * whether customised or not, and any operator role an admin built by
     * hand. An untouched Operator Admin would get it from `permissions:sync`
     * anyway; this reaches the customised one. The permission row is created
     * here rather than waiting for `permissions:sync`, because the grant
     * needs its id now. Idempotent.
     */
    public function up(): void
    {
        $existing = DB::table('permissions')->where('name', 'messaging.manage-notice-chains')->where('guard_name', 'web')->value('id');
        $permissionId = $existing ?? (string) Str::ulid();

        if ($existing === null) {
            DB::table('permissions')->insert([
                'id' => $permissionId,
                'name' => 'messaging.manage-notice-chains',
                'guard_name' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $roleIds = DB::table('role_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('permissions.name', 'support.manage-escalation')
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
