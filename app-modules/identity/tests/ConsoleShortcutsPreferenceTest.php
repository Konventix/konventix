<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Data\AccountPreferencesData;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * D-SRC-13, D-SRC-14, #677: the console's plain-key shortcuts are a per-account
 * setting, on by default, offered in the profile settings on the operator's
 * host and nowhere else.
 */
function shortcutPreferenceAdmin(): User
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.pref.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    PermissionModel::query()->firstOrCreate(['name' => 'platform.access-admin', 'guard_name' => 'web']);

    $role = Role::query()->create(['name' => 'Pref Tester', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo(['platform.access-admin']);

    $admin = User::factory()->create();
    $admin->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return $admin;
}

it('reads an account with no stored value as on', function (): void {
    $user = User::factory()->create();
    $user->forceFill(['preferences' => null])->saveQuietly();

    expect($user->refresh()->preferences->consoleShortcuts)->toBeTrue()
        ->and($user->preferences->emailNotifications)->toBeTrue();
});

it('reads old and odd stored preferences without failing', function (mixed $stored, bool $shortcuts, bool $mail): void {
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['preferences' => json_encode($stored)]);

    $preferences = $user->refresh()->preferences;

    expect($preferences)->toBeInstanceOf(AccountPreferencesData::class)
        ->and($preferences->consoleShortcuts)->toBe($shortcuts)
        ->and($preferences->emailNotifications)->toBe($mail);
})->with([
    'saved before the field existed' => [['emailNotifications' => false], true, false],
    'a key a later release dropped' => [['legacyTheme' => 'x', 'consoleShortcuts' => false], false, true],
    'a number for a boolean' => [['consoleShortcuts' => 0], false, true],
    'a string for a boolean' => [['consoleShortcuts' => 'false'], false, true],
    'nonsense for a boolean' => [['consoleShortcuts' => ['no'], 'emailNotifications' => null], true, true],
    'an empty object' => [[], true, true],
]);

it('shares the preference with the console shell', function (bool $on): void {
    $admin = shortcutPreferenceAdmin();
    $admin->forceFill(['preferences' => new AccountPreferencesData(consoleShortcuts: $on)])->save();

    $this->actingAs($admin)
        ->get('http://admin.pref.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('admin.shortcuts', $on));
})->with([true, false]);

it('offers the switch in the profile settings on the operator host', function (): void {
    $admin = shortcutPreferenceAdmin();

    $this->actingAs($admin)
        ->get('http://admin.pref.test/settings/profile')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('consoleShortcuts.enabled', true));
});

it('does not offer the switch on a brand host', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/settings/profile')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('consoleShortcuts', null));
});

it('saves the switch per account and keeps the other preferences', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $user->forceFill(['preferences' => new AccountPreferencesData(emailNotifications: false)])->save();
    $other = User::factory()->create();

    $this->actingAs($user)->patch('/settings/shortcuts', ['enabled' => false])->assertRedirect('/settings/profile');

    expect($user->refresh()->preferences->consoleShortcuts)->toBeFalse()
        ->and($user->preferences->emailNotifications)->toBeFalse()
        ->and($other->refresh()->preferences->consoleShortcuts)->toBeTrue();

    $this->actingAs($user)->patch('/settings/shortcuts', ['enabled' => true])->assertRedirect();

    expect($user->refresh()->preferences->consoleShortcuts)->toBeTrue();
});

it('keeps the switch when the profile form is saved from a page without it', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $user->forceFill(['preferences' => new AccountPreferencesData(consoleShortcuts: false)])->save();

    $this->actingAs($user)
        ->patch('/settings/profile', ['name' => $user->name, 'email' => $user->email, 'username' => $user->username, 'visibility' => 'internal'])
        ->assertRedirect();

    expect($user->refresh()->preferences->consoleShortcuts)->toBeFalse();
});

it('needs a signed-in account and a yes or no', function (): void {
    $this->withBrand();

    $this->patch('/settings/shortcuts', ['enabled' => false])->assertRedirect();

    $user = User::factory()->create();
    $this->actingAs($user)->patch('/settings/shortcuts', [])->assertSessionHasErrors('enabled');
});
