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
use Konventix\Platform\Permissions\RoleConsoleReader;
use Spatie\Permission\PermissionRegistrar;

/**
 * Grants a brand role to a user referenced by ULID (decision log Round 6,
 * D-BATCH: Platform owns the role-assignment screen; no Identity model
 * import). The pivot is written through spatie's own `Role::users()`
 * morph relation with a raw key — the model class behind it comes from the
 * auth guard's provider config, so no `use Konventix\Identity\...` exists
 * anywhere in this module (ADR-0004).
 *
 * The `brand_id` team column on the pivot is set explicitly from the
 * role's own brand (ADR-0013: teams are bound to brand_id) rather than
 * relying on ambient registrar state — assignment happens on the operator
 * host, where no brand is resolved.
 */
final class AssignRoleToUser implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

            $alreadyAssigned = $role->users()
                ->wherePivot($teamKey, $role->getAttribute($teamKey))
                ->whereKey($userId)
                ->exists();

            if ($alreadyAssigned) {
                return;
            }

            $this->guardRoleHeld($role);

            // Dry run (#741): the guards ran; nothing is attached and the cache is left alone.
            // The people who would hold the role go in the notes for the endpoint's answer.
            if (app(DryRunContext::class)->active()) {
                app(DryRunContext::class)->note('roleMemberIds', [...app(RoleConsoleReader::class)->memberIds($role), $userId]);

                return;
            }

            $role->users()->attach($userId, [
                $teamKey => $role->getAttribute($teamKey),
            ]);

            AfterCommit::dispatch(new RoleActionRecorded('platform.role-assigned', (string) $role->getKey(), (string) $role->getAttribute($teamKey), ['user_id' => $userId]));
        });

        app(DryRunContext::class)->unlessDryRun(fn () => $this->registrar->forgetCachedPermissions());
    }
}
