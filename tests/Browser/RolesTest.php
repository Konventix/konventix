<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Roles (#754, #695): a person may edit roles without holding every
 * capability, but may only take away a capability they hold themselves. The
 * refusal comes back on the capabilities list, and the role is left as it was.
 */
it('refuses to take a capability away that the editor does not hold, under the list', function (): void {
    // An operator console user who may manage roles and open the console,
    // and nothing else. `*.localhost` because Chromium resolves it.
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.roles.localhost'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    $editorRole = Role::query()->create(['name' => 'Role Editor', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $editorRole->givePermissionTo(
        collect(['platform.access-admin', 'platform.manage-roles'])
            ->map(fn (string $name): Permission => Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']))
            ->all(),
    );
    $editor = User::factory()->create();
    $editor->assignRole($editorRole);
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();

    // A brand's role holding something the editor does not.
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'SXLan', 'slug' => 'roles-browser']);
    $crew = Role::query()->create(['name' => 'Door Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    $crew->givePermissionTo([
        Permission::query()->firstOrCreate(['name' => 'platform.view-media', 'guard_name' => 'web']),
        Permission::query()->firstOrCreate(['name' => 'messaging.manage-message-templates', 'guard_name' => 'web']),
    ]);

    $this->actingAs($editor);

    $page = browserOpen(browserUrl("/admin/roles/{$crew->getKey()}/edit", 'admin.roles.localhost'));

    $page->assertSee('Capabilities');
    $page->page()->locator('[id="perm-messaging.manage-message-templates"]')->click();
    browserPress($page, 'Save role');

    $page->assertSee('You can only remove capabilities you hold yourself: messaging.manage-message-templates')
        ->assertNoJavaScriptErrors();

    // Refused, so nothing was written.
    expect($crew->refresh()->permissions()->pluck('name')->sort()->values()->all())
        ->toBe(['messaging.manage-message-templates', 'platform.view-media']);
});
