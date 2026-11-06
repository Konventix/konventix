<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Actions\Concerns\GuardsRoleWrites;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\DryRun\DryRunContext;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\RoleActionRecorded;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Revokes a brand role from a user referenced by ULID — the inverse of
 * `AssignRoleToUser`, same boundary reasoning (D-BATCH, ADR-0004).
 */
final class RevokeRoleFromUser implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use GuardsRoleWrites;

    public function __construct(
        private readonly PermissionRegistrar $registrar,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageRoles;
    }

    /** Step 5 (R50): the role's team is in reach — a brand of the scope, or the operator team for an operator user. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $role = $arguments[0] ?? null;

        return $role instanceof Role && $this->mayActOnTeam($actor, (string) $role->getAttribute('brand_id'));
    }

    public function handle(Role $role, string $userId): void
    {
        DB::transaction(function () use ($role, $userId): void {
            $teamKey = (string) config('permission.column_names.team_foreign_key');

            // Dry run (#741): there is no guard beyond the row rule; nothing is detached and the
            // cache is left alone.
            if (app(DryRunContext::class)->active()) {
                return;
            }

            $detached = $role->users()
                ->wherePivot($teamKey, $role->getAttribute($teamKey))
                ->detach($userId);

            if ($detached > 0) {
                AfterCommit::dispatch(new RoleActionRecorded('platform.role-revoked', (string) $role->getKey(), (string) $role->getAttribute($teamKey), ['user_id' => $userId]));
            }
        });

        app(DryRunContext::class)->unlessDryRun(fn () => $this->registrar->forgetCachedPermissions());
    }
}
