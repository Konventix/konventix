<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * #562 (user decision 2026-10-20): the Sperrliste is the operator
     * admin's from the start. `messaging.manage-suppression-list` is granted
     * to every "Operator Admin" role — the seeded one (`default_key`
     * `platform.operator-admin`) whether the operator customised it or not,
     * and a legacy unstamped one on an operator team. An untouched role would
     * get it from `permissions:sync` anyway; this reaches the customised one.
     * Brand roles get it only by hand. The permission row is created here
     * rather than waiting for `permissions:sync`, because the grant needs its
     * id now. Idempotent.
     */
    public function up(): void
    {
        $existing = DB::table('permissions')->where('name', 'messaging.manage-suppression-list')->where('guard_name', 'web')->value('id');
        $permissionId = $existing ?? (string) Str::ulid();

        if ($existing === null) {
            DB::table('permissions')->insert([
                'id' => $permissionId,
                'name' => 'messaging.manage-suppression-list',
                'guard_name' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $roleIds = DB::table('roles')
            ->whereIn('brand_id', DB::table('operators')->select('id'))
            ->where(fn ($query) => $query
                ->where('default_key', 'platform.operator-admin')
                ->orWhere(fn ($legacy) => $legacy->whereNull('default_key')->where('name', 'Operator Admin')))
            ->pluck('id');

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
