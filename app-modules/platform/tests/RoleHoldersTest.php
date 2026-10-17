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

it('reads the holders of several keys on several brands in one query', function (): void {
    $a = Brand::factory()->create();
    $b = Brand::factory()->create();
    $c = Brand::factory()->create();
    $deskA = User::factory()->create();
    $deskB = User::factory()->create();
    $tech = User::factory()->create();
    $other = User::factory()->create();

    roleHoldersGrant(roleHoldersRole($a->id, 'Support Desk', [], 'support.desk'), $deskA, $a->id);
    roleHoldersGrant(roleHoldersRole($b->id, 'Helpdesk', [], 'support.desk', true), $deskB, $b->id);
    roleHoldersGrant(roleHoldersRole($b->id, 'Technik'), $tech, $b->id);
    roleHoldersGrant(roleHoldersRole($c->id, 'Technik'), $other, $c->id);
    // The same user holding the key on both brands counts once.
    roleHoldersGrant(roleHoldersRole($c->id, 'Support Desk', [], 'support.desk'), $deskA, $c->id);

    DB::enableQueryLog();
    $holders = (new RoleHolders)->userIdsWithRoleKeys([$a->id, $b->id], ['default:support.desk', 'name:Technik', 'name:Nobody', 'broken']);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($holders['default:support.desk'])->toEqualCanonicalizing([$deskA->id, $deskB->id])
        ->and($holders['name:Technik'])->toBe([$tech->id])
        ->and($holders['name:Nobody'])->toBe([])
        ->and($holders['broken'])->toBe([])
        ->and(array_keys($holders))->toEqualCanonicalizing(['default:support.desk', 'name:Technik', 'name:Nobody', 'broken'])
        ->and($queries)->toBe(1);
});

it('answers every key empty for no brands or only malformed keys', function (): void {
    $a = Brand::factory()->create();
    roleHoldersGrant(roleHoldersRole($a->id, 'Technik'), User::factory()->create(), $a->id);

    $holders = new RoleHolders;

    expect($holders->userIdsWithRoleKeys([], ['name:Technik']))->toBe(['name:Technik' => []])
        ->and($holders->userIdsWithRoleKeys([$a->id], ['other:x']))->toBe(['other:x' => []])
        ->and($holders->userIdsWithRoleKeys([$a->id], []))->toBe([]);
});

it('leaves api tokens out of the batch holders as well', function (): void {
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

    expect((new RoleHolders)->userIdsWithRoleKeys([$a->id], ['name:Technik']))->toBe(['name:Technik' => [$user->id]]);
});

it('orders labels and brand ids by the brand order it is given', function (): void {
    $a = Brand::factory()->create();
    $b = Brand::factory()->create();

    roleHoldersRole($a->id, 'Support Desk', [], 'support.desk');
    roleHoldersRole($b->id, 'Helpdesk', [], 'support.desk', true);

    $holders = new RoleHolders;
    $forward = $holders->rolesForBrands([$a->id, $b->id])[0];
    $reverse = $holders->rolesForBrands([$b->id, $a->id])[0];

    expect($forward['label'])->toBe('Support Desk / Helpdesk')
        ->and($forward['brandIds'])->toBe([$a->id, $b->id])
        ->and($reverse['label'])->toBe('Helpdesk / Support Desk')
        ->and($reverse['brandIds'])->toBe([$b->id, $a->id]);
});

it('matches a default key only on the default_key column and ignores another role granting the permission', function (): void {
    $a = Brand::factory()->create();

    roleHoldersRole($a->id, 'Desk', ['support.view-requests'], 'support.desk');
    roleHoldersRole($a->id, 'Other', ['support.view-requests']);

    $holders = new RoleHolders;

    expect($holders->brandIdsWhereRoleGrants('default:support.desk', [$a->id], 'support.view-requests'))->toBe([$a->id])
        ->and($holders->brandIdsWhereRoleGrants('default:other', [$a->id], 'support.view-requests'))->toBe([])
        ->and($holders->brandIdsWhereRoleGrants('name:Desk', [$a->id], 'support.view-requests'))->toBe([]);
});
