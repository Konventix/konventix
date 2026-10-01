<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions\Imports;

use BackedEnum;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Role;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Grants brand roles, named by default key, to an imported account.
 * Additive and idempotent: nothing is ever taken away.
 */
final class AssignImportedAccountRoles implements AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    /**
     * @param  list<string>  $roles
     * @return list<string>
     */
    public function handle(Brand $brand, string $source, string $reference, array $roles): array
    {
        $this->guard($roles);

        $id = app(ExternalReferences::class)->find($source, ImportAccount::ENTITY, $reference, (string) $brand->getKey());

        if ($id === null) {
            throw new NotFoundHttpException;
        }

        DB::transaction(fn () => $this->assign($brand, $id, $roles));

        return $roles;
    }

    /**
     * Granting roles is the console's `platform.manage-roles`, not part of
     * `platform.import-data`: an import-only token must not mint admins.
     *
     * @param  list<string>  $roles
     *
     * @throws AuthorizationException
     */
    public function guard(array $roles): void
    {
        if ($roles !== [] && ! app(ActorContext::class)->current()?->can(Permission::ManageRoles)) {
            throw new AuthorizationException;
        }
    }

    /**
     * @param  list<string>  $roles
     *
     * @throws ValidationException on a key the brand has no role for
     */
    public function assign(Brand $brand, string $userId, array $roles): void
    {
        foreach ($roles as $defaultKey) {
            $role = Role::query()->where('brand_id', $brand->getKey())->where('default_key', $defaultKey)->first();

            if ($role === null) {
                throw ValidationException::withMessages(['roles' => "Role {$defaultKey} does not exist on this brand; run roles:sync first."]);
            }

            app(AssignRoleToUser::class)->handle($role, $userId);
        }
    }
}
