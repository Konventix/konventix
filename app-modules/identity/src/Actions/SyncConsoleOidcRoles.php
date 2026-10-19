<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Events\ConsoleRoleGrantedByOidc;
use Konventix\Identity\Events\ConsoleRoleRevokedByOidc;
use Konventix\Identity\Models\ConsoleOidcRoleGrant;
use Konventix\Identity\Models\ConsoleOidcRoleMapping;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Actions\RevokeRoleFromUser;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Role;

/**
 * The role half of a console OIDC sign-in (#534, spec §5): grant every
 * mapped role the account lacks and record it; revoke every recorded grant
 * no group maps to any more and drop the record. A role the account already
 * holds without a record was assigned by hand: it is neither recorded nor
 * ever revoked here, even when a mapping names it.
 *
 * System-only; `SignInWithConsoleOidc` calls it with `->handle()`. The pivot
 * is written through Platform's `AssignRoleToUser`/`RevokeRoleFromUser`,
 * which take the team (operator or brand) from the role row itself.
 */
final class SyncConsoleOidcRoles implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function __construct(
        private readonly AssignRoleToUser $assign,
        private readonly RevokeRoleFromUser $revoke,
    ) {}

    /**
     * The roles the groups map to — exact names (R8), one per role, without
     * mappings whose role has been deleted since (R1).
     *
     * @param  list<string>  $groups
     * @return Collection<int, Role>
     */
    public function desiredFor(array $groups): Collection
    {
        if ($groups === []) {
            return new Collection;
        }

        $roleIds = ConsoleOidcRoleMapping::query()
            ->whereIn('group', $groups)
            ->pluck('role_id')
            ->unique()
            ->values()
            ->all();

        return Role::query()->whereIn('id', $roleIds)->orderBy('id')->get();
    }

    /**
     * @param  Collection<int, Role>  $desired
     * @return array{granted: int, revoked: int}
     */
    public function handle(User $user, Collection $desired): array
    {
        return DB::transaction(function () use ($user, $desired): array {
            $userId = (string) $user->getKey();

            /** @var list<string> $held */
            $held = DB::table((string) config('permission.table_names.model_has_roles'))
                ->where('model_type', $user->getMorphClass())
                ->where('model_id', $userId)
                ->pluck('role_id')
                ->map(strval(...))
                ->all();

            $grants = ConsoleOidcRoleGrant::query()
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->get()
                ->keyBy('role_id');

            $granted = 0;

            foreach ($desired as $role) {
                $roleId = (string) $role->getKey();

                // Held already: granted here before (recorded) or by hand
                // (never recorded, never touched).
                if (in_array($roleId, $held, true)) {
                    continue;
                }

                $this->assign->handle($role, $userId);

                if (! $grants->has($roleId)) {
                    ConsoleOidcRoleGrant::query()->create([
                        'user_id' => $userId,
                        'role_id' => $roleId,
                        'brand_id' => $this->brandOf($role),
                    ]);
                }

                AfterCommit::dispatch(new ConsoleRoleGrantedByOidc($userId, $roleId, (string) $role->name, $this->brandOf($role)));
                $granted++;
            }

            $desiredIds = $desired->map(fn (Role $role): string => (string) $role->getKey())->all();
            $revoked = 0;

            foreach ($grants as $roleId => $grant) {
                $roleId = (string) $roleId;

                if (in_array($roleId, $desiredIds, true)) {
                    continue;
                }

                $role = Role::query()->find($roleId);

                if ($role instanceof Role && in_array($roleId, $held, true)) {
                    $this->revoke->handle($role, $userId);
                    AfterCommit::dispatch(new ConsoleRoleRevokedByOidc($userId, $roleId, (string) $role->name, $this->brandOf($role)));
                    $revoked++;
                }

                $grant->delete();
            }

            return ['granted' => $granted, 'revoked' => $revoked];
        });
    }

    /** The role's brand, or null for an operator role (its team is the operator, ADR-0029). */
    private function brandOf(Role $role): ?string
    {
        $team = (string) $role->getAttribute((string) config('permission.column_names.team_foreign_key'));

        return Brand::query()->whereKey($team)->exists() ? $team : null;
    }
}
