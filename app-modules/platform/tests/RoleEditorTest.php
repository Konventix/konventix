<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Role CRUD in the operator console (ADR-0013: capabilities are enums,
 * roles are data): create per brand, grant against the discovered
 * catalogue, refuse what no module declares.
 */
function roleEditorOperator(array $permissions = ['platform.access-admin', 'platform.manage-roles']): array
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.roleedit.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Role Editor',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

it('creates a role for the brand and sends the operator to the grant screen', function (): void {
    [$operator, $admin] = roleEditorOperator();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 're-create']);

    $response = $this->actingAs($admin)
        ->post('http://admin.roleedit.test/admin/roles', [
            'brand_id' => $brand->getKey(),
            'name' => 'Door Crew',
        ]);

    $role = Role::query()->where('brand_id', $brand->getKey())->where('name', 'Door Crew')->sole();
    $response->assertRedirect("http://admin.roleedit.test/admin/roles/{$role->getKey()}/edit");
});

it('refuses a duplicate role name within one brand', function (): void {
    [$operator, $admin] = roleEditorOperator();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 're-dupe']);

    Role::query()->create(['name' => 'Door Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);

    $this->actingAs($admin)
        ->post('http://admin.roleedit.test/admin/roles', [
            'brand_id' => $brand->getKey(),
            'name' => 'Door Crew',
        ])
        ->assertSessionHasErrors('name');
});

it('renders the grant screen from the discovered catalogue', function (): void {
    [$operator, $admin] = roleEditorOperator();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'SXLan', 'slug' => 're-edit']);

    $role = Role::query()->create(['name' => 'Door Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);

    $this->actingAs($admin)
        ->get("http://admin.roleedit.test/admin/roles/{$role->getKey()}/edit")
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $page->component('admin/roles/Edit')
                ->where('role.name', 'Door Crew')
                ->where('role.brandName', 'SXLan')
                ->has('catalog');

            $catalog = collect($page->toArray()['props']['catalog']);
            // A brand role is offered the brand-grantable catalogue only (#163).
            expect($catalog->firstWhere('module', 'platform')['permissions'])
                ->toContain('platform.access-admin')
                ->not->toContain('platform.manage-roles')
                ->and($catalog->firstWhere('module', 'admission')['permissions'])
                ->toContain('admission.print-badge');
        });
});

it('renames a role and syncs its grants, refusing undeclared capabilities', function (): void {
    // The editor holds what it grants (#695).
    [$operator, $admin] = roleEditorOperator(['platform.access-admin', 'platform.manage-roles', 'admission.print-badge', 'commerce.view-orders']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 're-update']);

    $role = Role::query()->create(['name' => 'Door Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);

    $this->actingAs($admin)
        ->put("http://admin.roleedit.test/admin/roles/{$role->getKey()}", [
            'name' => 'Entrance Team',
            'permissions' => ['admission.print-badge', 'commerce.view-orders'],
        ])
        ->assertRedirect();

    $role->refresh();
    expect($role->name)->toBe('Entrance Team')
        ->and($role->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['admission.print-badge', 'commerce.view-orders']);

    // A grant no module declares is refused — the catalogue is the law.
    $this->actingAs($admin)
        ->put("http://admin.roleedit.test/admin/roles/{$role->getKey()}", [
            'name' => 'Entrance Team',
            'permissions' => ['made.up-capability'],
        ])
        ->assertSessionHasErrors('permissions');

    expect($role->refresh()->permissions)->toHaveCount(2);
});

it('refuses, with a message on the permissions field, a grant the editor does not hold (#695)', function (): void {
    [$operator, $admin] = roleEditorOperator();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 're-held']);

    $role = Role::query()->create(['name' => 'Door Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);

    $this->actingAs($admin)
        ->put("http://admin.roleedit.test/admin/roles/{$role->getKey()}", [
            'name' => 'Door Crew',
            'permissions' => ['admission.print-badge'],
        ])
        ->assertSessionHasErrors('permissions');

    expect($role->refresh()->permissions)->toHaveCount(0);
});

it('requires manage-roles for the editor', function (): void {
    [$operator, $admin] = roleEditorOperator(permissions: ['platform.access-admin']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 're-perm']);

    $role = Role::query()->create(['name' => 'Door Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);

    $this->actingAs($admin)
        ->get("http://admin.roleedit.test/admin/roles/{$role->getKey()}/edit")
        ->assertForbidden();
});

it('stamps a role as customized the moment the operator edits it', function (): void {
    [$operator, $admin] = roleEditorOperator(['platform.access-admin', 'platform.manage-roles', 'admission.print-badge']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 're-stamp']);

    $role = Role::query()->create(['name' => 'Door Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey(), 'default_key' => 'admission.entrance-staff']);

    $this->actingAs($admin)
        ->put("http://admin.roleedit.test/admin/roles/{$role->getKey()}", [
            'name' => 'Door Crew',
            'permissions' => ['admission.print-badge'],
        ])
        ->assertRedirect();

    expect($role->refresh()->customized_at)->not->toBeNull();
});

it('refuses, with a message on the permissions field, stripping a capability the editor does not hold, and lets them strip one they hold (R1)', function (): void {
    [$operator, $admin] = roleEditorOperator();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 're-strip']);
    PermissionModel::query()->firstOrCreate(['name' => 'admission.print-badge', 'guard_name' => 'web']);
    $role = Role::query()->create(['name' => 'Door Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    $role->givePermissionTo('admission.print-badge');

    $this->actingAs($admin)
        ->put("http://admin.roleedit.test/admin/roles/{$role->getKey()}", ['name' => 'Door Crew', 'permissions' => []])
        ->assertSessionHasErrors('permissions');

    expect($role->refresh()->permissions->pluck('name')->all())->toBe(['admission.print-badge']);

    // Whatever the editor holds is theirs to remove.
    $role->syncPermissions(['platform.manage-roles']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->actingAs($admin)
        ->put("http://admin.roleedit.test/admin/roles/{$role->getKey()}", ['name' => 'Door Crew', 'permissions' => []])
        ->assertSessionHasNoErrors();

    expect($role->refresh()->permissions)->toHaveCount(0);
});
