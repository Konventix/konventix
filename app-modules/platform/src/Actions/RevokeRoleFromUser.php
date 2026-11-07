<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\Concerns\GuardsRoleWrites;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\DryRun\DryRunContext;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\RoleActionRecorded;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Permissions\MaterializeOperatorAdminRole;
use Spatie\Permission\PermissionRegistrar;

/**
 * Revokes a brand role from a user referenced by ULID — the inverse of
 * `AssignRoleToUser`, same boundary reasoning (D-BATCH, ADR-0004).
 *
 * Two guards beyond the team (R2): a role is taken away only by someone who
 * holds everything it grants (the rule of `AssignRoleToUser`, otherwise a
 * weak role manager could strip a stronger account), and nobody takes the
 * operator's admin role from its last holder, which would lock the instance
 * out of its own console. A call with no actor in context (the OIDC sync
 * revokes what it granted, merge and erasure write the pivot themselves) is
 * not constrained; a system actor from the dispatcher is held to the
 * last-holder rule too.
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

            $holds = $role->users()
                ->wherePivot($teamKey, $role->getAttribute($teamKey))
                ->whereKey($userId)
                ->exists();

            if ($holds) {
                $this->guardRoleHeld($role, revoking: true);
                $this->guardLastOperatorAdmin($role, $teamKey);
            }

            // Dry run (#741): the guards ran; nothing is detached and the cache is left alone.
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

    private function guardLastOperatorAdmin(Role $role, string $teamKey): void
    {
        if (app(ActorContext::class)->current() === null) {
            return;
        }

        $isAdminRole = $role->getAttribute('default_key') === MaterializeOperatorAdminRole::DEFAULT_KEY
            || ($role->getAttribute('default_key') === null && $role->name === MaterializeOperatorAdminRole::NAME);

        if (! $isAdminRole) {
            return;
        }

        $holders = $role->users()->wherePivot($teamKey, $role->getAttribute($teamKey))->count();

        if ($holders <= 1) {
            throw ValidationException::withMessages([
                'user_id' => __('The operator\'s admin role cannot be taken from its last holder: nobody would be left to run the console. Give it to someone else first.'),
            ]);
        }
    }
}
