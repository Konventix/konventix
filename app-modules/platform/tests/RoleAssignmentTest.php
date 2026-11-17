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
use Spatie\Permission\PermissionRegistrar;

/**
 * Decision log Round 6 D-BATCH: Platform owns the role-assignment screen;
 * users are referenced by ULID, no Identity model import in src/ (the
 * controller resolves the pivot through spatie's own morph relation).
 */
function rolesOperator(array $permissions = ['platform.access-admin', 'platform.manage-roles']): array
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.roles.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Operator Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

function brandRole(string $brandId, string $name = 'Event Manager'): Role
{
    return Role::query()->create([
        'name' => $name,
        'guard_name' => 'web',
        'brand_id' => $brandId,
    ]);
}

it('lists a brand role with its members on the index', function (): void {
    [$operator, $admin] = rolesOperator();

    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $role = brandRole($brand->id);
    $member = User::factory()->create();

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $member->getMorphClass(),
        'model_id' => $member->id,
        'brand_id' => $brand->id,
    ]);

    $this->actingAs($admin)
        ->get("http://admin.roles.test/admin/roles?brand={$brand->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/roles/Index')
            ->where('selectedBrandId', $brand->id)
            ->has('roles', 1)
            ->where('roles.0.name', 'Event Manager')
            ->where('roles.0.members.0.id', $member->id));
});

it('assigns a brand role to a user referenced by ULID', function (): void {
    [$operator, $admin] = rolesOperator();

    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $role = brandRole($brand->id);
    $member = User::factory()->create();

    $this->actingAs($admin)
        ->from("http://admin.roles.test/admin/roles?brand={$brand->id}")
        ->post('http://admin.roles.test/admin/roles/assign', [
            'role_id' => $role->id,
            'user_id' => $member->id,
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('model_has_roles', [
        'role_id' => $role->id,
        'model_id' => $member->id,
        'brand_id' => $brand->id,
    ]);

    // The grant is real: under the brand's team context the user holds it.
    app(PermissionRegistrar::class)->setPermissionsTeamId($brand->id);
    expect($member->fresh()->hasRole('Event Manager'))->toBeTrue();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

it('revokes a brand role from a user', function (): void {
    [$operator, $admin] = rolesOperator();

    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $role = brandRole($brand->id);
    $member = User::factory()->create();

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $member->getMorphClass(),
        'model_id' => $member->id,
        'brand_id' => $brand->id,
    ]);

    $this->actingAs($admin)
        ->post('http://admin.roles.test/admin/roles/revoke', [
            'role_id' => $role->id,
            'user_id' => $member->id,
        ])
        ->assertRedirect();

    $this->assertDatabaseMissing('model_has_roles', [
        'role_id' => $role->id,
        'model_id' => $member->id,
    ]);
});

it('403s role assignment without the manage-roles capability', function (): void {
    [$operator, $admin] = rolesOperator(['platform.access-admin']);

    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $role = brandRole($brand->id);

    $this->actingAs($admin)
        ->post('http://admin.roles.test/admin/roles/assign', [
            'role_id' => $role->id,
            'user_id' => User::factory()->create()->id,
        ])
        ->assertForbidden();
});

it('defaults the brand to the console selection when the page carries none', function (): void {
    [$operator, $admin] = rolesOperator();

    // Named so the alphabetical fallback is deterministic. Both belong to
    // the operator: the console selection and the roles page only take
    // brands in the user's scope (#163).
    $this->withBrand(Brand::factory()->for($operator)->create(['name' => 'Aardvark Brand']));
    $selected = Brand::factory()->for($operator)->create(['name' => 'Zeta Brand']);

    $this->actingAs($admin)
        ->get('http://admin.roles.test/admin/roles')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selectedBrandId', Brand::query()->orderBy('name')->value('id')));

    $this->actingAs($admin)
        ->put('http://admin.roles.test/admin/selection', ['brandId' => $selected->getKey(), 'eventId' => null])
        ->assertRedirect();

    $this->actingAs($admin)
        ->get('http://admin.roles.test/admin/roles')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selectedBrandId', $selected->getKey()));

    // The page's own select still wins — it is a required choice, not a filter.
    $this->actingAs($admin)
        ->get('http://admin.roles.test/admin/roles?brand='.Brand::query()->orderBy('name')->value('id'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selectedBrandId', Brand::query()->orderBy('name')->value('id')));
});

it('tells the operator which roles are module defaults and which they have edited', function (): void {
    [$operator, $admin] = rolesOperator();
    $brand = Brand::factory()->for($operator)->create(['slug' => 'ra-defaults']);
    Role::query()->create(['name' => 'Registration Desk', 'guard_name' => 'web', 'brand_id' => $brand->getKey(), 'default_key' => 'registration.desk']);
    Role::query()->create(['name' => 'Our Editors', 'guard_name' => 'web', 'brand_id' => $brand->getKey(), 'default_key' => 'content.editor', 'customized_at' => now()]);

    $this->actingAs($admin)
        ->get('http://admin.roles.test/admin/roles?brand='.$brand->getKey())
        ->assertInertia(function (AssertableInertia $page): void {
            $roles = collect($page->toArray()['props']['roles'])->keyBy('name');
            expect($roles['Registration Desk']['defaultKey'])->toBe('registration.desk')
                ->and($roles['Registration Desk']['customized'])->toBeFalse()
                ->and($roles['Our Editors']['customized'])->toBeTrue();
        });
});

it('lists only the brands the user may see, plus the operator scope for operator users', function (): void {
    [$operator, $admin] = rolesOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'rl-a', 'name' => 'RL A']);
    Brand::factory()->create(['operator_id' => Operator::factory(), 'slug' => 'rl-foreign']);

    $this->actingAs($admin)
        ->get('http://admin.roles.test/admin/roles')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('brands.0.id', $a->getKey())
            ->where('brands.1.operator', true));
});

it('404s a brand user editing another brand\'s role', function (): void {
    [$operator] = rolesOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'rl-mine']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'rl-theirs']);
    $theirs = brandRole($b->getKey());
    $user = brandConsoleUser($a, ['platform.access-admin', 'platform.manage-roles']);

    $this->actingAs($user)->get("http://admin.roles.test/admin/roles/{$theirs->getKey()}/edit")->assertNotFound();
});

it('creates a brand role with console entry pre-granted', function (): void {
    [$operator, $admin] = rolesOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'rl-entry']);

    $this->actingAs($admin)
        ->post('http://admin.roles.test/admin/roles', ['brand_id' => $a->getKey(), 'name' => 'Door'])
        ->assertRedirect();

    expect(Role::query()->where('brand_id', $a->getKey())->where('name', 'Door')->first()?->hasPermissionTo('platform.access-admin'))->toBeTrue();
});

it('offers a brand role only the brand-grantable catalogue', function (): void {
    [$operator, $admin] = rolesOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'rl-cat']);
    $role = brandRole($a->getKey());

    $this->actingAs($admin)
        ->get("http://admin.roles.test/admin/roles/{$role->getKey()}/edit")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('operatorScope', false)
            ->where('consoleEntry', 'platform.access-admin')
            ->where('catalog', fn ($groups) => ! collect($groups)->flatMap(fn ($g) => $g['permissions'])->contains('platform.manage-operator')));
});

it('lets an operator user create an operator-scope role, starting empty', function (): void {
    [$operator, $admin] = rolesOperator();

    $this->actingAs($admin)
        ->post('http://admin.roles.test/admin/roles', ['brand_id' => $operator->getKey(), 'name' => 'Finance'])
        ->assertRedirect();

    expect(Role::query()->where('brand_id', $operator->getKey())->where('name', 'Finance')->sole()->permissions)->toBeEmpty();
});

it('404s creating a role for a brand outside the scope', function (): void {
    [, $admin] = rolesOperator();
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory(), 'slug' => 'rl-out']);

    $this->actingAs($admin)
        ->post('http://admin.roles.test/admin/roles', ['brand_id' => $foreign->getKey(), 'name' => 'Door'])
        ->assertNotFound();
});

// ---- User search for the assign field (#377) ----

function searchUsersUrl(string $term): string
{
    return 'http://admin.roles.test/admin/roles/users?'.http_build_query(['q' => $term]);
}

function memberOf(Brand $brand, array $attributes): User
{
    $user = User::factory()->create($attributes);
    BrandMembership::withoutBrandScope()->forceCreate(['brand_id' => $brand->getKey(), 'user_id' => $user->getKey(), 'first_seen_at' => now()]);

    return $user;
}

it('finds only accounts of the brand user\'s own brand', function (): void {
    [$operator] = rolesOperator();
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'us-mine']);
    $theirs = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'us-theirs']);
    $inside = memberOf($mine, ['name' => 'Zora Findme', 'email' => 'zora@example.test']);
    memberOf($theirs, ['name' => 'Zack Findme', 'email' => 'zack@example.test']);
    User::factory()->create(['name' => 'Zed Findme', 'email' => 'zed@example.test']);
    $actor = brandConsoleUser($mine, ['platform.access-admin', 'platform.manage-roles']);

    $this->actingAs($actor)
        ->getJson(searchUsersUrl('findme'))
        ->assertOk()
        ->assertExactJson(['users' => [['id' => $inside->getKey(), 'name' => 'Zora Findme', 'email' => 'zora@example.test', 'username' => $inside->username]]]);
});

it('lets an operator user find every account', function (): void {
    [$operator, $admin] = rolesOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'us-a']);
    memberOf($a, ['name' => 'Yara Everyone', 'email' => 'yara@example.test']);
    User::factory()->create(['name' => 'Yves Everyone', 'email' => 'yves@example.test']);

    $this->actingAs($admin)
        ->getJson(searchUsersUrl('everyone'))
        ->assertOk()
        ->assertJsonCount(2, 'users');
});

it('matches by email, treats percent and underscore literally and caps the hits at ten', function (): void {
    [, $admin] = rolesOperator();
    User::factory()->create(['name' => 'Literal', 'email' => 'a_b@example.test']);
    User::factory()->create(['name' => 'Decoy', 'email' => 'axb@example.test']);
    User::factory()->count(12)->sequence(fn ($s) => ['name' => 'Bulk '.$s->index, 'email' => "bulk{$s->index}@crowd.test"])->create();

    $this->actingAs($admin)->getJson(searchUsersUrl('a_b@'))->assertJsonCount(1, 'users')->assertJsonPath('users.0.name', 'Literal');
    $this->actingAs($admin)->getJson(searchUsersUrl('%'))->assertJsonCount(0, 'users');
    $this->actingAs($admin)->getJson(searchUsersUrl('@crowd.test'))->assertJsonCount(10, 'users');
});

it('finds an account by its username, with or without the @', function (): void {
    [, $admin] = rolesOperator();
    User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'countess@example.test', 'username' => 'adal']);

    foreach (['adal', '@adal'] as $term) {
        $this->actingAs($admin)->getJson(searchUsersUrl($term))
            ->assertOk()
            ->assertJsonCount(1, 'users')
            ->assertJsonPath('users.0.username', 'adal');
    }
});

it('keeps % and _ literal in the username match', function (): void {
    [, $admin] = rolesOperator();
    User::factory()->create(['name' => 'Underscore', 'email' => 'u1@example.test', 'username' => 'a_b']);
    User::factory()->create(['name' => 'Decoy', 'email' => 'u2@example.test', 'username' => 'axb']);

    $this->actingAs($admin)->getJson(searchUsersUrl('a_b'))
        ->assertJsonCount(1, 'users')
        ->assertJsonPath('users.0.username', 'a_b');
});

it('answers nothing for a term shorter than two characters', function (): void {
    [, $admin] = rolesOperator();
    User::factory()->create(['name' => 'Quentin']);

    $this->actingAs($admin)->getJson(searchUsersUrl('q'))->assertOk()->assertJsonCount(0, 'users');
});

it('403s the user search without the manage-roles capability', function (): void {
    [, $admin] = rolesOperator(['platform.access-admin']);

    $this->actingAs($admin)->getJson(searchUsersUrl('anyone'))->assertForbidden();
});

it('shows role members by name and email, and falls back to the ULID for a deleted account', function (): void {
    [$operator, $admin] = rolesOperator();
    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $role = brandRole($brand->id);
    $member = User::factory()->create(['name' => 'Mona Member', 'email' => 'mona@example.test', 'username' => 'mona-m']);
    $ghost = (string) Str::ulid();

    foreach ([$member->id, $ghost] as $id) {
        DB::table('model_has_roles')->insert([
            'role_id' => $role->id,
            'model_type' => $member->getMorphClass(),
            'model_id' => $id,
            'brand_id' => $brand->id,
        ]);
    }

    $this->actingAs($admin)
        ->get("http://admin.roles.test/admin/roles?brand={$brand->id}")
        ->assertInertia(function (AssertableInertia $page) use ($member, $ghost): void {
            $members = collect($page->toArray()['props']['roles'][0]['members'])->keyBy('id');
            expect($members[$member->id])->toMatchArray(['name' => 'Mona Member', 'email' => 'mona@example.test', 'username' => 'mona-m'])
                ->and($members[$ghost])->toMatchArray(['name' => null, 'email' => null, 'username' => null]);
        });
});

it('answers an array-valued q with a validation error, not a 500', function (): void {
    [, $admin] = rolesOperator();

    $this->actingAs($admin)->getJson('http://admin.roles.test/admin/roles/users?q[]=x')->assertUnprocessable();
});

it('throttles the user search to sixty a minute', function (): void {
    [, $admin] = rolesOperator();

    foreach (range(1, 60) as $n) {
        $this->actingAs($admin)->getJson(searchUsersUrl('nobody'))->assertOk();
    }

    $this->actingAs($admin)->getJson(searchUsersUrl('nobody'))->assertStatus(429);
});

it('gives a brand user only the ULID for a member outside their brand, and treats an empty name as none', function (): void {
    [$operator] = rolesOperator();
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'nm-mine']);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'nm-other']);
    $role = brandRole($mine->getKey());
    $inside = memberOf($mine, ['name' => '', 'email' => 'blank@example.test']);
    $outside = memberOf($other, ['name' => 'Olga Outside', 'email' => 'olga@example.test']);
    $actor = brandConsoleUser($mine, ['platform.access-admin', 'platform.manage-roles']);

    foreach ([$inside, $outside] as $member) {
        DB::table('model_has_roles')->insert([
            'role_id' => $role->id,
            'model_type' => $member->getMorphClass(),
            'model_id' => $member->id,
            'brand_id' => $mine->id,
        ]);
    }

    $this->actingAs($actor)
        ->get("http://admin.roles.test/admin/roles?brand={$mine->id}")
        ->assertInertia(function (AssertableInertia $page) use ($inside, $outside): void {
            $members = collect(collect($page->toArray()['props']['roles'])->firstWhere('name', 'Event Manager')['members'])->keyBy('id');
            expect($members[$outside->id])->toMatchArray(['name' => null, 'email' => null])
                ->and($members[$inside->id])->toMatchArray(['name' => null, 'email' => 'blank@example.test']);
        });
});

// ---- Console scope: what a brand user can and cannot reach (#370) ----

it('404s a brand user updating, assigning or revoking another brand\'s role, and writes nothing', function (): void {
    [$operator] = rolesOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'rl-s-mine']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'rl-s-theirs']);
    $theirs = brandRole($b->getKey(), 'Theirs');
    $holder = User::factory()->create();
    $newcomer = User::factory()->create();
    DB::table('model_has_roles')->insert([
        'role_id' => $theirs->getKey(),
        'model_type' => $holder->getMorphClass(),
        'model_id' => $holder->getKey(),
        'brand_id' => $b->getKey(),
    ]);
    $user = brandConsoleUser($a, ['platform.access-admin', 'platform.manage-roles']);

    $this->actingAs($user);
    $this->put("http://admin.roles.test/admin/roles/{$theirs->getKey()}", ['name' => 'Hijacked', 'permissions' => ['platform.access-admin']])->assertNotFound();
    $this->post('http://admin.roles.test/admin/roles/assign', ['role_id' => $theirs->getKey(), 'user_id' => $newcomer->getKey()])->assertNotFound();
    $this->post('http://admin.roles.test/admin/roles/revoke', ['role_id' => $theirs->getKey(), 'user_id' => $holder->getKey()])->assertNotFound();

    expect($theirs->fresh()->name)->toBe('Theirs')
        ->and($theirs->fresh()->permissions)->toBeEmpty();
    $this->assertDatabaseMissing('model_has_roles', ['role_id' => $theirs->getKey(), 'model_id' => $newcomer->getKey()]);
    $this->assertDatabaseHas('model_has_roles', ['role_id' => $theirs->getKey(), 'model_id' => $holder->getKey()]);
});

it('keeps the operator scope out of a brand user\'s reach', function (): void {
    [$operator] = rolesOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'rl-o-mine']);
    $operatorRole = Role::query()->where('brand_id', $operator->getKey())->sole();
    $target = User::factory()->create();
    $user = brandConsoleUser($a, ['platform.access-admin', 'platform.manage-roles']);

    $this->actingAs($user);
    $this->get("http://admin.roles.test/admin/roles/{$operatorRole->getKey()}/edit")->assertNotFound();
    $this->put("http://admin.roles.test/admin/roles/{$operatorRole->getKey()}", ['name' => 'Taken over'])->assertNotFound();
    $this->post('http://admin.roles.test/admin/roles/assign', ['role_id' => $operatorRole->getKey(), 'user_id' => $target->getKey()])->assertNotFound();
    $this->post('http://admin.roles.test/admin/roles', ['brand_id' => $operator->getKey(), 'name' => 'Sneaky'])->assertNotFound();

    // Asking for the operator scope on the index falls back to the brand's own roles.
    $this->get("http://admin.roles.test/admin/roles?brand={$operator->getKey()}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('selectedBrandId', $a->getKey()));

    expect($operatorRole->fresh()->name)->toBe('Operator Admin')
        ->and(Role::query()->where('name', 'Sneaky')->exists())->toBeFalse();
    $this->assertDatabaseMissing('model_has_roles', ['role_id' => $operatorRole->getKey(), 'model_id' => $target->getKey()]);
});

it('hides the operator entry from a brand user\'s role index', function (): void {
    [$operator] = rolesOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'rl-i-mine']);
    $user = brandConsoleUser($a, ['platform.access-admin', 'platform.manage-roles']);

    $this->actingAs($user)
        ->get('http://admin.roles.test/admin/roles')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('brands', fn ($brands): bool => collect($brands)->pluck('id')->all() === [$a->getKey()]
                && collect($brands)->every(fn (array $brand): bool => ($brand['operator'] ?? false) === false)));
});

it('opens the operator-scope role on the edit screen for an operator user, with the full catalogue', function (): void {
    [$operator, $admin] = rolesOperator();
    $operatorRole = Role::query()->where('brand_id', $operator->getKey())->sole();

    $this->actingAs($admin)
        ->get("http://admin.roles.test/admin/roles/{$operatorRole->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/roles/Edit')
            ->where('operatorScope', true)
            ->where('role.brandId', $operator->getKey())
            ->where('catalog', fn ($groups): bool => collect($groups)->flatMap(fn ($g) => $g['permissions'])->contains('platform.manage-operator')));
});

it('shows an untouched default role through the catalog and a customised one as stored', function (): void {
    [$operator, $admin] = rolesOperator();
    $admin->forceFill(['locale' => 'de'])->save();

    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $untouched = brandRole($brand->id, 'Entrance Desk');
    $untouched->forceFill(['default_key' => 'admission.entrance'])->save();
    $custom = brandRole($brand->id, 'Entrance Desk Nord');
    $custom->forceFill(['default_key' => 'admission.entrance-nord', 'customized_at' => now()])->save();
    $renamed = brandRole($brand->id, 'Entrance Desk Sued');
    $renamed->forceFill(['default_key' => null])->save();

    $this->actingAs($admin)
        ->get("http://admin.roles.test/admin/roles?brand={$brand->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('roles', fn ($roles) => collect($roles)->pluck('displayName', 'name')->all() === [
                'Entrance Desk' => 'Einlass',
                'Entrance Desk Nord' => 'Entrance Desk Nord',
                'Entrance Desk Sued' => 'Entrance Desk Sued',
            ]));

    app()->setLocale('en');
    expect($untouched->displayName())->toBe('Entrance Desk');
    app()->setLocale('de');
    expect($untouched->displayName())->toBe('Einlass')
        ->and($custom->displayName())->toBe('Entrance Desk Nord');
});

it('refuses, with a message on the user field, taking a stronger role from its holder (R2)', function (): void {
    [$operator, $admin] = rolesOperator();
    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    PermissionModel::query()->firstOrCreate(['name' => 'admission.print-badge', 'guard_name' => 'web']);
    $role = brandRole($brand->id);
    $role->givePermissionTo('admission.print-badge');
    $member = User::factory()->create();
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($brand->id);
    $member->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    $this->actingAs($admin)
        ->post('http://admin.roles.test/admin/roles/revoke', ['role_id' => $role->id, 'user_id' => $member->id])
        ->assertSessionHasErrors('user_id');

    expect($role->users()->count())->toBe(1);
});

it('refuses taking Operator Admin from its last holder, and allows it once someone else holds it too (R2)', function (): void {
    [$operator, $admin] = rolesOperator();
    $adminRole = Role::query()->where('brand_id', $operator->getKey())->where('name', 'Operator Admin')->sole();

    $this->actingAs($admin)
        ->post('http://admin.roles.test/admin/roles/revoke', ['role_id' => $adminRole->id, 'user_id' => $admin->id])
        ->assertSessionHasErrors('user_id');

    expect($adminRole->users()->count())->toBe(1);

    $second = User::factory()->create();
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $second->assignRole($adminRole);
    $registrar->setPermissionsTeamId(null);

    $this->actingAs($admin)
        ->post('http://admin.roles.test/admin/roles/revoke', ['role_id' => $adminRole->id, 'user_id' => $second->id])
        ->assertSessionHasNoErrors();

    expect($adminRole->users()->count())->toBe(1);
});
