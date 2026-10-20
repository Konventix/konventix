<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * #516 / step-5 R69: capabilities no code checks. Their enum cases go in
     * the same release; `permissions:sync` only reports orphans, so the rows
     * — and every grant of them, on any role or directly on a model — are
     * deleted here. Grants first, so the result does not depend on the
     * foreign keys' delete rules. Idempotent.
     */
    public const array REMOVED = [
        'registration.issue-invitation-tokens',
        'admission.issue-admissions',
        'admission.revoke-admissions',
        'admission.scan-check-in',
        'admission.manage-badge-templates',
        'resources.manage-resources',
        'event.reschedule-event',
        'identity.reset-user-two-factor',
        'identity.view-user-sessions',
        'identity.revoke-user-sessions',
        'identity.impersonate-user',
        'platform.view-cross-brand',
        'platform.manage-brand-domains',
        'commerce.cancel-invoices',
        'messaging.view-suppression-list',
    ];

    public function up(): void
    {
        $tables = config('permission.table_names');
        $pivotKey = config('permission.column_names.permission_pivot_key') ?? 'permission_id';
        $permissions = $tables['permissions'] ?? 'permissions';

        $ids = DB::table($permissions)->whereIn('name', self::REMOVED)->pluck('id');

        if ($ids->isNotEmpty()) {
            // One unit: a failure between the deletes must not leave rows
            // without their grants cleaned, or grants without their rows.
            DB::transaction(function () use ($tables, $pivotKey, $permissions, $ids): void {
                DB::table($tables['role_has_permissions'] ?? 'role_has_permissions')->whereIn($pivotKey, $ids)->delete();
                DB::table($tables['model_has_permissions'] ?? 'model_has_permissions')->whereIn($pivotKey, $ids)->delete();
                DB::table($permissions)->whereIn('id', $ids)->delete();
            });
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // The enum cases are gone; a grant is data and is not restored.
    }
};
