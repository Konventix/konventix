<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Realtime\OperatorReverbApp;
use Spatie\Permission\PermissionRegistrar;

/**
 * Which Reverb application a page talks to (#374, D-RVB-03): the brand's on
 * a brand host, the operator console's own on the admin host — plus the
 * endpoint Echo authorises private channels at, and which of the two it is.
 */
function reverbShareConsoleAdmin(): User
{
    $operator = Operator::factory()->create(['admin_host' => 'admin.reverbshare.test']);
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    PermissionModel::query()->firstOrCreate(['name' => 'platform.access-admin', 'guard_name' => 'web']);
    $role = Role::query()->create(['name' => 'Operator Admin', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo(['platform.access-admin']);

    $admin = User::factory()->create();
    $admin->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return $admin;
}

it('shares the operator console app and the console auth route on the admin host', function (): void {
    $admin = reverbShareConsoleAdmin();
    $operatorApp = OperatorReverbApp::fromConfig(config());

    $this->actingAs($admin)
        ->get('http://admin.reverbshare.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('reverb.key', $operatorApp?->key)
            ->where('reverb.authEndpoint', '/admin/broadcasting/auth')
            ->where('reverb.app', 'operator'));
});

it('shares the brand\'s own app and the default auth route on a brand host', function (): void {
    $brand = Brand::factory()->withDomain('reverbshare.test')->create();

    $this->get('http://reverbshare.test/')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('reverb.key', $brand->reverb_app_key)
            ->where('reverb.authEndpoint', null)
            ->where('reverb.app', 'brand'));
});

it('shares a null key, still marked as the operator app, on an admin host without an operator Reverb app', function (): void {
    $admin = reverbShareConsoleAdmin();
    // The encrypter is built from the real key first; only the derivation reads the emptied config.
    app('encrypter');
    config(['app.key' => '', 'reverb.operator' => ['app_id' => null, 'key' => null, 'secret' => null]]);

    expect(OperatorReverbApp::fromConfig(config()))->toBeNull();

    $this->actingAs($admin)
        ->get('http://admin.reverbshare.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('reverb.key', null)
            ->where('reverb.authEndpoint', '/admin/broadcasting/auth')
            ->where('reverb.app', 'operator'));
});
