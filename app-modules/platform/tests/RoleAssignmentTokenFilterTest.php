<?php

declare(strict_types=1);

use Konventix\Extensibility\Models\ApiToken;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

it('does not list API tokens as members of a role', function (): void {
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.tokenfilter.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    $permissions = ['platform.access-admin', 'platform.manage-roles'];
    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Operator Admin', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $token = ApiToken::factory()->create(['operator_id' => $operator->getKey()]);
    $token->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    $this->actingAs($admin)
        ->get("http://admin.tokenfilter.test/admin/roles?brand={$operator->getKey()}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('roles.0.members', fn ($members) => collect($members)->pluck('id')->all() === [$admin->id]));
});
