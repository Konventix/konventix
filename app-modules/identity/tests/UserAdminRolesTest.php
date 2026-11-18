<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Permissions\MaterializeOperatorAdminRole;
use Spatie\Permission\PermissionRegistrar;

/**
 * #800 part 3: give and take away a role from the account page, with exactly
 * the rules of Konsole › Rollen, because it is the same Actions and the same
 * finder: `platform.manage-roles`, a team in the viewer's reach, only a role
 * whose capabilities the viewer holds, the last operator admin stays. Host
 * `admin.console-admin.test`; helpers are prefixed `userRoles*`.
 */
const USER_ROLES_HOST = 'http://admin.console-admin.test/admin/users/';

/**
 * @param  list<string>  $permissions
 * @return array{0: User, 1: Operator, 2: Brand}
 */
function userRolesViewer(array $permissions = ['platform.access-admin', 'identity.view-users', 'platform.manage-roles']): array
{
    [$operator, $admin] = identityConsoleAdmin($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'ur-'.Str::lower(Str::random(6))]);

    return [$admin, $operator, $brand];
}

/** @param  list<string>  $permissions */
function userRolesRole(string $team, string $name, array $permissions = []): Role
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($team);

    foreach ($permissions as $permission) {
        PermissionModel::query()->firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => $name, 'guard_name' => 'web', 'brand_id' => $team]);
    $role->givePermissionTo($permissions);
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();

    return $role;
}

function userRolesMember(Brand $brand): User
{
    $user = User::factory()->create();
    BrandMembership::factory()->create(['user_id' => $user->getKey(), 'brand_id' => $brand->getKey()]);

    return $user;
}

function userRolesHolds(User $user, Role $role): bool
{
    return DB::table('model_has_roles')->where('model_id', $user->getKey())->where('role_id', $role->getKey())->exists();
}

function userRolesAudit(string $action, Role $role): int
{
    return DB::table('audit_log_entries')->where('action', $action)->where('subject_id', $role->getKey())->count();
}

it('lists the held roles with their ids and offers only the roles the viewer may give', function (): void {
    [$admin, $operator, $brand] = userRolesViewer();
    $user = userRolesMember($brand);
    $held = userRolesRole((string) $brand->getKey(), 'Door staff');
    $free = userRolesRole((string) $brand->getKey(), 'Cashier');
    $tooStrong = userRolesRole((string) $brand->getKey(), 'Finance', ['platform.manage-api-tokens']);
    $operatorRole = userRolesRole((string) $operator->getKey(), 'Operator helper');
    app(PermissionRegistrar::class)->setPermissionsTeamId($brand->getKey());
    $user->assignRole($held);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->actingAs($admin)->get(USER_ROLES_HOST.$user->getKey().'/edit')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canManageRoles', true)
            ->where('roles.0.id', $held->getKey())
            ->where('roles.0.brand', $brand->name)
            ->where('roleOptions', function ($options) use ($free, $held, $tooStrong, $operatorRole): bool {
                $ids = collect($options)->pluck('id');

                // The viewer's own role is offered too: they hold everything it grants.
                return $ids->contains($free->getKey())
                    && $ids->contains($operatorRole->getKey())
                    && ! $ids->contains($held->getKey())
                    && ! $ids->contains($tooStrong->getKey())
                    && collect($options)->firstWhere('id', $operatorRole->getKey())['brand'] === __('Operator');
            }));
});

it('offers no roles to a viewer who may not manage roles', function (): void {
    [$admin, , $brand] = userRolesViewer(['platform.access-admin', 'identity.view-users']);
    $user = userRolesMember($brand);
    userRolesRole((string) $brand->getKey(), 'Cashier');

    $this->actingAs($admin)->get(USER_ROLES_HOST.$user->getKey().'/edit')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canManageRoles', false)
            ->where('roleOptions', []));
});

it('gives a role through the same Action and audit entry as Konsole › Rollen', function (): void {
    [$admin, , $brand] = userRolesViewer();
    $user = userRolesMember($brand);
    $role = userRolesRole((string) $brand->getKey(), 'Cashier');

    $this->actingAs($admin)->post(USER_ROLES_HOST.$user->getKey().'/roles', ['role_id' => $role->getKey()])
        ->assertRedirect(USER_ROLES_HOST.$user->getKey().'/edit');

    expect(userRolesHolds($user, $role))->toBeTrue()
        ->and(userRolesAudit('platform.role-assigned', $role))->toBe(1);
});

it('takes a role away and audits it', function (): void {
    [$admin, , $brand] = userRolesViewer();
    $user = userRolesMember($brand);
    $role = userRolesRole((string) $brand->getKey(), 'Cashier');
    app(PermissionRegistrar::class)->setPermissionsTeamId($brand->getKey());
    $user->assignRole($role);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->actingAs($admin)->delete(USER_ROLES_HOST.$user->getKey().'/roles/'.$role->getKey())
        ->assertRedirect(USER_ROLES_HOST.$user->getKey().'/edit');

    expect(userRolesHolds($user, $role))->toBeFalse()
        ->and(userRolesAudit('platform.role-revoked', $role))->toBe(1);
});

it('refuses both without the role capability', function (): void {
    [$admin, , $brand] = userRolesViewer(['platform.access-admin', 'identity.view-users']);
    $user = userRolesMember($brand);
    $role = userRolesRole((string) $brand->getKey(), 'Cashier');

    $this->actingAs($admin)->post(USER_ROLES_HOST.$user->getKey().'/roles', ['role_id' => $role->getKey()])->assertForbidden();
    $this->actingAs($admin)->delete(USER_ROLES_HOST.$user->getKey().'/roles/'.$role->getKey())->assertForbidden();

    expect(userRolesHolds($user, $role))->toBeFalse();
});

it('refuses a role whose capabilities the viewer does not hold, to give and to take away', function (): void {
    [$admin, , $brand] = userRolesViewer();
    $user = userRolesMember($brand);
    $strong = userRolesRole((string) $brand->getKey(), 'Finance', ['platform.manage-api-tokens']);

    $this->actingAs($admin)->post(USER_ROLES_HOST.$user->getKey().'/roles', ['role_id' => $strong->getKey()])->assertSessionHasErrors('user_id');
    expect(userRolesHolds($user, $strong))->toBeFalse();

    app(PermissionRegistrar::class)->setPermissionsTeamId($brand->getKey());
    $user->assignRole($strong);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->actingAs($admin)->delete(USER_ROLES_HOST.$user->getKey().'/roles/'.$strong->getKey())->assertSessionHasErrors('user_id');
    expect(userRolesHolds($user, $strong))->toBeTrue();
});

it('treats a role of a team outside the viewer\'s reach as not existing', function (): void {
    [$admin, , $brand] = userRolesViewer();
    $user = userRolesMember($brand);
    $foreignOperator = Operator::factory()->create();
    $foreignBrand = Brand::factory()->for($foreignOperator)->create(['slug' => 'ur-out-'.Str::lower(Str::random(4))]);
    $foreign = userRolesRole((string) $foreignBrand->getKey(), 'Foreign');

    $this->actingAs($admin)->post(USER_ROLES_HOST.$user->getKey().'/roles', ['role_id' => $foreign->getKey()])->assertNotFound();
    $this->actingAs($admin)->delete(USER_ROLES_HOST.$user->getKey().'/roles/'.$foreign->getKey())->assertNotFound();
});

it('treats an account outside the viewer\'s reach as not existing', function (): void {
    [$admin, , $brand] = userRolesViewer();
    $role = userRolesRole((string) $brand->getKey(), 'Cashier');
    $foreignBrand = Brand::factory()->for(Operator::factory()->create())->create(['slug' => 'ur-acc-'.Str::lower(Str::random(4))]);
    $stranger = userRolesMember($foreignBrand);

    $this->actingAs($admin)->post(USER_ROLES_HOST.$stranger->getKey().'/roles', ['role_id' => $role->getKey()])->assertNotFound();
    expect(userRolesHolds($stranger, $role))->toBeFalse();
});

it('keeps the last holder of the operator\'s admin role', function (): void {
    [$admin, $operator, $brand] = userRolesViewer();
    $user = userRolesMember($brand);
    $adminRole = userRolesRole((string) $operator->getKey(), MaterializeOperatorAdminRole::NAME);
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    $user->assignRole($adminRole);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->actingAs($admin)->delete(USER_ROLES_HOST.$user->getKey().'/roles/'.$adminRole->getKey())->assertSessionHasErrors('user_id');

    expect(userRolesHolds($user, $adminRole))->toBeTrue();
});

it('gives an operator role to an account on the operator\'s own team', function (): void {
    [$admin, $operator, $brand] = userRolesViewer();
    $user = userRolesMember($brand);
    $role = userRolesRole((string) $operator->getKey(), 'Operator helper');

    $this->actingAs($admin)->post(USER_ROLES_HOST.$user->getKey().'/roles', ['role_id' => $role->getKey()])->assertRedirect();

    expect(userRolesHolds($user, $role))->toBeTrue();
});
