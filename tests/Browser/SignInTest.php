<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Signing in to the console and out again (#754), through the real login
 * form: the one flow that starts without `actingAs()`.
 */
it('signs in to the operator console and signs out', function (): void {
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.signin.localhost'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $role = Role::query()->create(['name' => 'Console', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo(Permission::query()->firstOrCreate(['name' => 'platform.access-admin', 'guard_name' => 'web']));
    $user = User::factory()->create(['email' => 'ada@example.test']);
    $user->assignRole($role);
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();

    $page = browserOpen(browserUrl('/login', 'admin.signin.localhost'));

    $page->assertSee('Log in to your account')
        ->fill('email', 'ada@example.test')
        ->fill('password', 'password');
    browserPress($page, 'Log in');

    $page->assertPathBeginsWith('/admin')
        ->assertSee('Admin console');

    $page->page()->locator('[data-test="sidebar-menu-button"]')->click();
    $page->page()->locator('[data-test="logout-button"]')->click();

    $page->assertPathIs('/login')
        ->assertSee('Log in to your account')
        ->assertNoJavaScriptErrors();
});
