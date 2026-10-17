<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Permissions\RoleHolders;

/**
 * @param  list<string>  $permissions
 */
function roleHoldersRole(string $brandId, string $name, array $permissions = [], ?string $defaultKey = null, bool $customized = false): Role
{
    $role = Role::query()->create([
        'name' => $name,
        'guard_name' => 'web',
        'brand_id' => $brandId,
    ]);

    DB::table('roles')->where('id', $role->id)->update([
        'default_key' => $defaultKey,
        'customized_at' => $customized ? now() : null,
    ]);

    foreach ($permissions as $permission) {
        PermissionModel::query()->firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        $role->givePermissionTo($permission);
    }

    return $role->refresh();
}

function roleHoldersGrant(Role $role, User $user, string $brandId): void
{
    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
        'brand_id' => $brandId,
    ]);
}

it('lists one entry per key: default roles by key, hand-made roles by name', function (): void {
    $a = Brand::factory()->create();
    $b = Brand::factory()->create();

    roleHoldersRole($a->id, 'Support Desk', [], 'support.desk');
    roleHoldersRole($a->id, 'Technik');
    roleHoldersRole($b->id, 'Helpdesk', [], 'support.desk', true);
    roleHoldersRole($b->id, 'Technik');

    $roles = collect((new RoleHolders)->rolesForBrands([$a->id, $b->id]))->keyBy('key');

    expect($roles)->toHaveCount(2)
        ->and($roles['default:support.desk']['label'])->toBe('Support Desk / Helpdesk')
        ->and($roles['default:support.desk']['brandIds'])->toEqualCanonicalizing([$a->id, $b->id])
        ->and($roles['name:Technik']['brandIds'])->toEqualCanonicalizing([$a->id, $b->id]);
});

it('never lists a role of a team it was not asked about', function (): void {
    $a = Brand::factory()->create();
    $c = Brand::factory()->create();

    roleHoldersRole($a->id, 'Technik');
    roleHoldersRole($c->id, 'Brand C only');
    roleHoldersRole('01OPERATORTEAM00000000000A', 'Operator Admin');

    $keys = array_column((new RoleHolders)->rolesForBrands([$a->id]), 'key');

    expect($keys)->toBe(['name:Technik']);
});

it('reads the holders of a key on one brand only', function (): void {
    $a = Brand::factory()->create();
    $b = Brand::factory()->create();
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    roleHoldersGrant(roleHoldersRole($a->id, 'Technik'), $userA, $a->id);
    roleHoldersGrant(roleHoldersRole($b->id, 'Technik'), $userB, $b->id);

    expect((new RoleHolders)->userIdsWithRoleKey($a->id, 'name:Technik'))->toBe([$userA->id]);
});

it('keeps a hand-made name apart from a default role of the same name', function (): void {
    $a = Brand::factory()->create();
    $user = User::factory()->create();

    roleHoldersGrant(roleHoldersRole($a->id, 'Support Desk', [], 'support.desk'), $user, $a->id);

    $holders = new RoleHolders;

    expect($holders->userIdsWithRoleKey($a->id, 'name:Support Desk'))->toBe([])
        ->and($holders->userIdsWithRoleKey($a->id, 'default:support.desk'))->toBe([$user->id]);
});

it('leaves out api tokens holding the role', function (): void {
    $a = Brand::factory()->create();
    $user = User::factory()->create();
    $role = roleHoldersRole($a->id, 'Technik');

    roleHoldersGrant($role, $user, $a->id);
    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => 'Konventix\\Platform\\Models\\ApiToken',
        'model_id' => '01TOKEN000000000000000000',
        'brand_id' => $a->id,
    ]);

    expect((new RoleHolders)->userIdsWithRoleKey($a->id, 'name:Technik'))->toBe([$user->id]);
});

it('answers on which brands a role grants a permission', function (): void {
    $a = Brand::factory()->create();
    $b = Brand::factory()->create();

    roleHoldersRole($a->id, 'Technik', ['support.view-requests']);
    roleHoldersRole($b->id, 'Technik');

    expect((new RoleHolders)->brandIdsWhereRoleGrants('name:Technik', [$a->id, $b->id], 'support.view-requests'))->toBe([$a->id]);
});

it('answers nothing for a malformed key or no brands', function (): void {
    $a = Brand::factory()->create();
    roleHoldersRole($a->id, 'Technik', ['support.view-requests']);

    $holders = new RoleHolders;

    foreach (['Technik', 'name:', 'other:x'] as $key) {
        expect($holders->userIdsWithRoleKey($a->id, $key))->toBe([])
            ->and($holders->brandIdsWhereRoleGrants($key, [$a->id], 'support.view-requests'))->toBe([]);
    }

    expect($holders->rolesForBrands([]))->toBe([]);
});
