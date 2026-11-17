<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Events\UserAccountLocked;
use Konventix\Identity\Events\UserAccountUnlocked;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Operator-console account editing (ADR-0016: accounts are operator-global):
 * profile fields with the same email-un-verify rule the self-service form
 * applies, and lock/unlock as first producers of the account-state events.
 */
function userAdminOperator(array $permissions = [
    'platform.access-admin',
    'identity.view-users',
    'identity.manage-users',
    'identity.lock-user',
    'identity.unlock-user',
]): User
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.useredit.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'User Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return $admin;
}

it('renders the account page with memberships and roles', function (): void {
    $admin = userAdminOperator();
    $operator = Operator::query()->where('admin_host', 'admin.useredit.test')->sole();

    $brand = Brand::factory()->for($operator)->create(['name' => 'SXLan', 'slug' => 'ue-sxlan']);
    $user = User::factory()->create(['name' => 'Erika Muster', 'username' => 'erika-m']);

    (new BrandMembership([
        'user_id' => $user->getKey(),
        'first_seen_at' => now()->subDays(30),
    ]))->forceFill(['brand_id' => $brand->getKey()])->save();

    $this->actingAs($admin)
        ->get("http://admin.useredit.test/admin/users/{$user->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/users/Edit')
            ->where('user.name', 'Erika Muster')
            ->where('user.username', 'erika-m')
            ->where('user.state', 'active')
            ->where('memberships.0.brand', 'SXLan')
            ->has('roles'));
});

it('updates the account, un-verifying a changed email, and emits the contract event', function (): void {
    $admin = userAdminOperator();
    $user = User::factory()->create(['locale' => 'en']);

    Event::fake([UserProfileUpdated::class]);

    $this->actingAs($admin)
        ->put("http://admin.useredit.test/admin/users/{$user->getKey()}", [
            'name' => 'New Name',
            'email' => 'new-address@useredit.test',
            'locale' => 'de',
            'timezone' => 'Europe/Berlin',
        ])
        ->assertRedirect();

    $user->refresh();
    expect($user->name)->toBe('New Name')
        ->and($user->email)->toBe('new-address@useredit.test')
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->locale)->toBe('de')
        ->and($user->timezone)->toBe('Europe/Berlin');

    Event::assertDispatched(
        UserProfileUpdated::class,
        fn (UserProfileUpdated $event): bool => $event->userId === $user->getKey()
            && $event->email === 'new-address@useredit.test'
            && $event->locale === 'de',
    );
});

it('locks and unlocks the account, emitting each event once', function (): void {
    $admin = userAdminOperator();
    $user = User::factory()->create();

    Event::fake([UserAccountLocked::class, UserAccountUnlocked::class]);

    $this->actingAs($admin)
        ->post("http://admin.useredit.test/admin/users/{$user->getKey()}/lock", [
            'reason' => 'chargeback fraud',
        ])
        ->assertRedirect();

    expect($user->refresh()->state)->toBe(AccountState::Locked);

    // Locking again is a no-op, not a second fact.
    $this->actingAs($admin)
        ->post("http://admin.useredit.test/admin/users/{$user->getKey()}/lock", [
            'reason' => 'again',
        ])
        ->assertRedirect();

    Event::assertDispatchedTimes(UserAccountLocked::class, 1);
    Event::assertDispatched(
        UserAccountLocked::class,
        fn (UserAccountLocked $event): bool => $event->reasonCode === 'chargeback fraud',
    );

    $this->actingAs($admin)
        ->post("http://admin.useredit.test/admin/users/{$user->getKey()}/unlock")
        ->assertRedirect();

    expect($user->refresh()->state)->toBe(AccountState::Active);
    Event::assertDispatchedTimes(UserAccountUnlocked::class, 1);
});

it('requires manage-users for the update endpoint', function (): void {
    $admin = userAdminOperator(permissions: [
        'platform.access-admin',
        'identity.view-users',
    ]);
    $user = User::factory()->create();

    $this->actingAs($admin)
        ->put("http://admin.useredit.test/admin/users/{$user->getKey()}", [
            'name' => 'X',
            'email' => 'x@useredit.test',
            'locale' => 'de',
            'timezone' => 'UTC',
        ])
        ->assertForbidden();
});

it('resets a locale to default', function (): void {
    // ADR-0068 §4: null is "follows the brand", and the console has to be
    // able to hand a person back to it — before, the rule was `required`
    // and an account that had never chosen could not be saved at all.
    $admin = userAdminOperator();
    $user = User::factory()->create(['locale' => 'de']);

    $this->actingAs($admin)
        ->put("http://admin.useredit.test/admin/users/{$user->id}", [
            'name' => $user->name, 'email' => $user->email, 'locale' => '', 'timezone' => '',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($user->fresh()->locale)->toBeNull();
});

it('rejects a locale the instance does not ship', function (): void {
    $admin = userAdminOperator();
    $user = User::factory()->create();

    $this->actingAs($admin)
        ->put("http://admin.useredit.test/admin/users/{$user->id}", [
            'name' => $user->name, 'email' => $user->email, 'locale' => 'fr', 'timezone' => '',
        ])
        ->assertSessionHasErrors('locale');
});

it('404s a brand user opening an account with no tie to the active brand, and hides sibling brands', function (): void {
    // #163 C1: a brand user edits only accounts that are members of, or
    // hold a role on, the brand they work in — and sees only that brand.
    userAdminOperator();
    $operator = Operator::query()->where('admin_host', 'admin.useredit.test')->sole();
    $a = Brand::factory()->for($operator)->create(['name' => 'Alpha', 'slug' => 'ue-alpha']);
    $b = Brand::factory()->for($operator)->create(['name' => 'Beta', 'slug' => 'ue-beta']);
    $console = brandConsoleUser($a, ['platform.access-admin', 'identity.view-users']);

    $stranger = User::factory()->create();
    BrandMembership::factory()->create(['user_id' => $stranger->getKey(), 'brand_id' => $b->getKey()]);

    $member = User::factory()->create();
    BrandMembership::factory()->create(['user_id' => $member->getKey(), 'brand_id' => $a->getKey()]);
    BrandMembership::factory()->create(['user_id' => $member->getKey(), 'brand_id' => $b->getKey()]);

    $this->actingAs($console)
        ->get("http://admin.useredit.test/admin/users/{$stranger->getKey()}/edit")
        ->assertNotFound();

    $this->actingAs($console)
        ->get("http://admin.useredit.test/admin/users/{$member->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('memberships', fn ($rows): bool => collect($rows)->pluck('brand')->all() === ['Alpha']));
});

it('404s a brand user writing to an account with no tie to the active brand', function (): void {
    userAdminOperator();
    $operator = Operator::query()->where('admin_host', 'admin.useredit.test')->sole();
    $a = Brand::factory()->for($operator)->create(['name' => 'Alpha', 'slug' => 'uw-alpha']);
    $b = Brand::factory()->for($operator)->create(['name' => 'Beta', 'slug' => 'uw-beta']);
    $console = brandConsoleUser($a, ['platform.access-admin', 'identity.view-users', 'identity.manage-users', 'identity.lock-user', 'identity.unlock-user']);

    $stranger = User::factory()->create(['name' => 'Stranger']);
    BrandMembership::factory()->create(['user_id' => $stranger->getKey(), 'brand_id' => $b->getKey()]);

    $member = User::factory()->create(['name' => 'Member']);
    BrandMembership::factory()->create(['user_id' => $member->getKey(), 'brand_id' => $a->getKey()]);

    $base = 'http://admin.useredit.test/admin/users/';
    $payload = ['name' => 'Renamed', 'email' => $stranger->email, 'locale' => 'en', 'timezone' => 'Europe/Berlin'];

    $this->actingAs($console);
    $this->put($base.$stranger->getKey(), $payload)->assertNotFound();
    $this->post($base.$stranger->getKey().'/lock', ['reason' => 'nope'])->assertNotFound();
    $this->post($base.$stranger->getKey().'/unlock')->assertNotFound();
    $this->post($base.$stranger->getKey().'/merge/preview', ['email' => $member->email])->assertNotFound();
    $this->post($base.$stranger->getKey().'/merge', ['email' => $member->email])->assertNotFound();

    expect($stranger->refresh()->name)->toBe('Stranger')
        ->and($stranger->state)->toBe(AccountState::Active);

    // A member of the active brand is still reachable.
    $this->post($base.$member->getKey().'/lock', ['reason' => 'abuse'])->assertRedirect();
    expect($member->refresh()->state)->toBe(AccountState::Locked);
});

it('refuses a merge or preview that would close an account outside the brand user\'s reach', function (): void {
    userAdminOperator();
    $operator = Operator::query()->where('admin_host', 'admin.useredit.test')->sole();
    $a = Brand::factory()->for($operator)->create(['name' => 'Alpha', 'slug' => 'uc-alpha']);
    $b = Brand::factory()->for($operator)->create(['name' => 'Beta', 'slug' => 'uc-beta']);
    $console = brandConsoleUser($a, ['platform.access-admin', 'identity.view-users', 'identity.manage-users']);

    $survivor = User::factory()->create();
    BrandMembership::factory()->create(['user_id' => $survivor->getKey(), 'brand_id' => $a->getKey()]);
    $outsider = User::factory()->create();
    BrandMembership::factory()->create(['user_id' => $outsider->getKey(), 'brand_id' => $b->getKey()]);

    $base = 'http://admin.useredit.test/admin/users/'.$survivor->getKey();

    $this->actingAs($console);
    $this->post($base.'/merge/preview', ['email' => $outsider->email])->assertSessionHasErrors('email');
    $this->post($base.'/merge', ['email' => $outsider->email])->assertSessionHasErrors('email');

    expect($outsider->refresh()->state)->toBe(AccountState::Active);
});

it('lets a brand user open an account tied to the active brand only through a role, and shows just that role', function (): void {
    userAdminOperator();
    $operator = Operator::query()->where('admin_host', 'admin.useredit.test')->sole();
    $a = Brand::factory()->for($operator)->create(['name' => 'Alpha', 'slug' => 'ur-alpha']);
    $b = Brand::factory()->for($operator)->create(['name' => 'Beta', 'slug' => 'ur-beta']);
    $console = brandConsoleUser($a, ['platform.access-admin', 'identity.view-users']);

    // No membership anywhere: the only tie is a role on Alpha (and one on Beta).
    $roleHolder = User::factory()->create();
    brandConsoleUser($a, ['platform.access-admin'], $roleHolder);
    brandConsoleUser($b, ['platform.access-admin'], $roleHolder);
    expect(BrandMembership::withoutBrandScope()->where('user_id', $roleHolder->getKey())->exists())->toBeFalse();

    $this->actingAs($console)
        ->get("http://admin.useredit.test/admin/users/{$roleHolder->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('memberships', [])
            ->where('roles', fn ($roles): bool => collect($roles)->pluck('brand')->unique()->values()->all() === ['Alpha']));
});

it('404s an operator user on an account known only to another operator, for every write and for merge', function (): void {
    $admin = userAdminOperator();
    $operator = Operator::query()->where('admin_host', 'admin.useredit.test')->sole();
    $own = Brand::factory()->for($operator)->create(['slug' => 'uo-own']);
    $foreignBrand = Brand::factory()->for(Operator::factory()->create())->create(['slug' => 'uo-foreign']);

    $foreigner = User::factory()->create(['name' => 'Foreigner']);
    BrandMembership::factory()->create(['user_id' => $foreigner->getKey(), 'brand_id' => $foreignBrand->getKey()]);

    $ours = User::factory()->create(['name' => 'Ours']);
    BrandMembership::factory()->create(['user_id' => $ours->getKey(), 'brand_id' => $own->getKey()]);

    $base = 'http://admin.useredit.test/admin/users/';
    $payload = ['name' => 'Renamed', 'email' => $foreigner->email, 'locale' => 'en', 'timezone' => 'Europe/Berlin'];

    $this->actingAs($admin);
    $this->get($base.$foreigner->getKey().'/edit')->assertNotFound();
    $this->put($base.$foreigner->getKey(), $payload)->assertNotFound();
    $this->post($base.$foreigner->getKey().'/lock', ['reason' => 'nope'])->assertNotFound();
    $this->post($base.$foreigner->getKey().'/unlock')->assertNotFound();
    $this->post($base.$foreigner->getKey().'/merge/preview', ['email' => $ours->email])->assertNotFound();
    $this->post($base.$foreigner->getKey().'/merge', ['email' => $ours->email])->assertNotFound();

    // Naming the foreign account as the one to close answers like an unknown address.
    $this->post($base.$ours->getKey().'/merge/preview', ['email' => $foreigner->email])->assertSessionHasErrors('email');
    $this->post($base.$ours->getKey().'/merge', ['email' => $foreigner->email])->assertSessionHasErrors('email');

    expect($foreigner->refresh()->name)->toBe('Foreigner')
        ->and($foreigner->state)->toBe(AccountState::Active);

    // Own accounts, and a member of both operators, stay reachable.
    BrandMembership::factory()->create(['user_id' => $foreigner->getKey(), 'brand_id' => $own->getKey()]);
    $this->post($base.$ours->getKey().'/lock', ['reason' => 'abuse'])->assertRedirect();
    $this->get($base.$foreigner->getKey().'/edit')->assertOk();
});

/*
 * #486: the person search behind the account-merge card. `ManageUsers`, like
 * the merge it feeds, and only accounts in the searcher's reach.
 */
it('finds an account by username for a ManageUsers admin, with only what the combobox needs', function (): void {
    $admin = userAdminOperator();
    $brand = Brand::factory()->for(Operator::query()->where('admin_host', 'admin.useredit.test')->sole())->create();
    $countess = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@x.test', 'username' => 'countess']);
    BrandMembership::factory()->create(['user_id' => $countess->getKey(), 'brand_id' => $brand->getKey()]);

    $response = $this->actingAs($admin)->get('http://admin.useredit.test/admin/users/search?q=countess');

    $response->assertOk();
    expect($response->json('users.0'))->toBe([
        'id' => $countess->getKey(),
        'name' => 'Ada Lovelace',
        'email' => 'ada@x.test',
        'username' => 'countess',
    ]);
});

it('refuses the search without ManageUsers', function (): void {
    $admin = userAdminOperator(['platform.access-admin', 'identity.view-users']);

    $this->actingAs($admin)
        ->get('http://admin.useredit.test/admin/users/search?q=countess')
        ->assertForbidden();
});

it('does not find a person of another brand for a brand user, but finds one of their own', function (): void {
    userAdminOperator();
    $operator = Operator::query()->where('admin_host', 'admin.useredit.test')->sole();
    $a = Brand::factory()->for($operator)->create(['name' => 'Alpha', 'slug' => 'us-alpha']);
    $b = Brand::factory()->for($operator)->create(['name' => 'Beta', 'slug' => 'us-beta']);
    $console = brandConsoleUser($a, ['platform.access-admin', 'identity.view-users', 'identity.manage-users']);

    $own = User::factory()->create(['username' => 'owncountess']);
    BrandMembership::factory()->create(['user_id' => $own->getKey(), 'brand_id' => $a->getKey()]);
    $foreign = User::factory()->create(['username' => 'foreigncountess']);
    BrandMembership::factory()->create(['user_id' => $foreign->getKey(), 'brand_id' => $b->getKey()]);

    $response = $this->actingAs($console)->get('http://admin.useredit.test/admin/users/search?q=countess');

    $response->assertOk();
    expect(array_column($response->json('users'), 'id'))->toBe([$own->getKey()]);
});

it('does not find an account known only to another operator, for an operator user', function (): void {
    $admin = userAdminOperator();
    $operator = Operator::query()->where('admin_host', 'admin.useredit.test')->sole();
    $own = Brand::factory()->for($operator)->create(['slug' => 'us-own']);
    $foreignBrand = Brand::factory()->for(Operator::factory()->create())->create(['slug' => 'us-foreign']);

    $ours = User::factory()->create(['username' => 'ourcountess']);
    BrandMembership::factory()->create(['user_id' => $ours->getKey(), 'brand_id' => $own->getKey()]);
    $foreigner = User::factory()->create(['username' => 'foreigncountess']);
    BrandMembership::factory()->create(['user_id' => $foreigner->getKey(), 'brand_id' => $foreignBrand->getKey()]);
    $fresh = User::factory()->create(['username' => 'freshcountess']);

    $response = $this->actingAs($admin)->get('http://admin.useredit.test/admin/users/search?q=countess');

    $response->assertOk();
    expect(array_column($response->json('users'), 'id'))->toEqualCanonicalizing([$ours->getKey(), $fresh->getKey()]);
});
