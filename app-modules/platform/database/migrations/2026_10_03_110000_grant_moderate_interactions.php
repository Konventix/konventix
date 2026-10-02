<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * D-INT-08: `platform.moderate-interactions` replaces
     * `content.moderate-comments` and the report half of
     * `community.moderate-community`; every role holding either keeps
     * moderating. The permission row is created here rather than waiting for
     * `permissions:sync`, because the grant needs its id now. Idempotent.
     *
     * Untouched *default* roles are re-derived from their module's enum on
     * the next `permissions:sync` (ADR-0045), so an untouched "Content
     * Editor" loses the grant again — moderation then lives with the new
     * "Moderator" default and "Brand Admin". The release notes say so.
     */
    public function up(): void
    {
        $existing = DB::table('permissions')->where('name', 'platform.moderate-interactions')->where('guard_name', 'web')->value('id');
        $permissionId = $existing ?? (string) Str::ulid();

        if ($existing === null) {
            DB::table('permissions')->insert([
                'id' => $permissionId,
                'name' => 'platform.moderate-interactions',
                'guard_name' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $roleIds = DB::table('role_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->whereIn('permissions.name', ['content.moderate-comments', 'community.moderate-community'])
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
