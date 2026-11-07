<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Permissions\MaterializeOperatorAdminRole;
use Konventix\Platform\Permissions\PermissionCatalog;
use Spatie\Permission\PermissionRegistrar;

/**
 * Roles and who holds them through the token API (#741): the console's role
 * pages over the same Query and Actions, so the answers, the refusals (#695,
 * #734) and the audit trail are the console's. Helper names are prefixed
 * `roleApi`.
 */

/**
 * A token holding `$permissions` at the operator, and the brand `sxlan`.
 *
 * @param  list<string>  $permissions
 * @return array{secret: string, brand: Brand, operator: Operator, token: ApiToken}
 */
function roleApiWorld(array $permissions = ['platform.manage-roles', 'platform.view-media', 'platform.manage-media']): array
{
    [$operator, $token, $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    return ['secret' => $secret, 'brand' => $brand, 'operator' => $operator, 'token' => $token];
}

/** @param  list<string>  $permissions */
function roleApiRole(string $teamId, string $name, array $permissions = []): Role
{
    $role = Role::query()->create(['name' => $name, 'guard_name' => 'web', 'brand_id' => $teamId]);

    foreach ($permissions as $permission) {
        PermissionModel::query()->firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $role->syncPermissions($permissions);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $role;
}

/** Gives a person a role under the role's own team, as the assign Action does. */
function roleApiGive(User $user, Role $role): void
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($role->brand_id);
    $user->assignRole($role);
    $registrar->setPermissionsTeamId(null);
}

/** @return list<string> */
function roleApiAudited(): array
{
    return DB::table('audit_log_entries')->where('action', 'like', 'platform.role-%')->orderBy('id')->pluck('action')->all();
}

it('lists the roles of a brand with their capabilities and member ids, and records the personal-data read', function (): void {
    ['secret' => $secret, 'brand' => $brand] = roleApiWorld();
    $crew = roleApiRole($brand->getKey(), 'Crew', ['platform.view-media']);
    roleApiRole($brand->getKey(), 'Admins');
    $user = User::factory()->create();
    $crew->users()->attach($user->getKey(), ['brand_id' => $brand->getKey()]);

    $response = $this->getJson(apiUrl('roles?brand=sxlan'), apiHeaders($secret))->assertOk()
        ->assertJsonPath('meta.count', 2)
        ->assertJsonPath('data.0.name', 'Admins')
        ->assertJsonPath('data.1.name', 'Crew')
        ->assertJsonPath('data.1.permissions', ['platform.view-media'])
        ->assertJsonPath('data.1.memberIds', [$user->getKey()])
        ->assertJsonPath('data.1.operatorScope', false)
        ->assertJsonMissingPath('data.1.brand_id');

    expect($response->json('data.*.teamId'))->each->toBe($brand->getKey())
        ->and(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->count())->toBe(1);
});

it('lists every team in reach when no brand is named, and shows one role', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'operator' => $operator] = roleApiWorld();
    $crew = roleApiRole($brand->getKey(), 'Crew');

    $names = $this->getJson(apiUrl('roles'), apiHeaders($secret))->assertOk()->json('data.*.name');

    expect($names)->toContain('Crew')->and(count($names))->toBeGreaterThan(1);

    $this->getJson(apiUrl("roles/{$crew->getKey()}"), apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.id', $crew->getKey())
        ->assertJsonPath('data.teamId', $brand->getKey());

    $operatorRole = roleApiRole($operator->getKey(), 'Platform ops');
    $this->getJson(apiUrl("roles/{$operatorRole->getKey()}"), apiHeaders($secret))->assertOk()->assertJsonPath('data.operatorScope', true);
});

it('answers 404 for another operator\'s brand and role, and for an unknown brand or role', function (): void {
    ['secret' => $secret] = roleApiWorld();
    $other = Operator::factory()->create();
    $foreignBrand = Brand::factory()->create(['operator_id' => $other->getKey(), 'slug' => 'foreign']);
    $foreignRole = Role::query()->create(['name' => 'Theirs', 'guard_name' => 'web', 'brand_id' => $foreignBrand->getKey()]);
    $headers = apiHeaders($secret);

    $this->getJson(apiUrl('roles?brand=foreign'), $headers)->assertNotFound();
    $this->getJson(apiUrl('roles?brand=nowhere'), $headers)->assertNotFound();
    $this->getJson(apiUrl("roles/{$foreignRole->getKey()}"), $headers)->assertNotFound();
    $this->putJson(apiUrl("roles/{$foreignRole->getKey()}"), ['name' => 'Mine'], $headers)->assertNotFound();
    $this->postJson(apiUrl('roles'), ['name' => 'Mine', 'brand' => 'foreign'], $headers)->assertNotFound();
    $this->postJson(apiUrl("roles/{$foreignRole->getKey()}/members"), ['userId' => User::factory()->create()->getKey()], $headers)->assertNotFound();
    $this->deleteJson(apiUrl("roles/{$foreignRole->getKey()}/members/".User::factory()->create()->getKey()), [], $headers)->assertNotFound();

    expect(roleApiAudited())->toBe([])->and($foreignRole->fresh()->name)->toBe('Theirs');
});

it('creates a brand role and an operator role with the capabilities the token holds, and audits the token', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'operator' => $operator, 'token' => $token] = roleApiWorld();
    $headers = apiHeaders($secret);

    $id = $this->postJson(apiUrl('roles'), ['name' => 'Library', 'brand' => 'sxlan', 'permissions' => ['platform.view-media', 'platform.manage-media']], $headers)
        ->assertCreated()
        ->assertJsonPath('data.name', 'Library')
        ->assertJsonPath('data.teamId', $brand->getKey())
        ->assertJsonPath('data.permissions', ['platform.manage-media', 'platform.view-media'])
        ->json('data.id');

    $operatorId = $this->postJson(apiUrl('roles'), ['name' => 'Ops', 'permissions' => ['platform.manage-roles']], $headers)
        ->assertCreated()->assertJsonPath('data.operatorScope', true)->json('data.id');

    expect(Role::query()->whereKey($id)->value('brand_id'))->toBe($brand->getKey())
        ->and(Role::query()->whereKey($operatorId)->value('brand_id'))->toBe($operator->getKey());

    $entry = DB::table('audit_log_entries')->where('action', 'platform.role-created')->where('subject_id', $id)->sole();
    expect($entry->actor_type)->toBe('api_token')
        ->and($entry->actor_id)->toBe((string) $token->getKey())
        ->and($entry->actor_user_id)->toBeNull();
});

it('refuses a capability the token does not hold, an operator-only one on a brand role, a duplicate and a bad body, and writes nothing', function (): void {
    ['secret' => $secret, 'brand' => $brand] = roleApiWorld();
    $headers = apiHeaders($secret);

    $this->postJson(apiUrl('roles'), ['name' => 'Mail', 'brand' => 'sxlan', 'permissions' => ['messaging.manage-message-templates']], $headers)
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('permissions');
    // The token holds manage-roles, but that is operator-only: never on a brand role.
    $this->postJson(apiUrl('roles'), ['name' => 'Roles', 'brand' => 'sxlan', 'permissions' => ['platform.manage-roles']], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('permissions');
    $this->postJson(apiUrl('roles'), ['name' => 'Nope', 'brand' => 'sxlan', 'permissions' => ['no.such-thing']], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('permissions');
    $this->postJson(apiUrl('roles'), ['brand' => 'sxlan'], $headers)->assertStatus(422)->assertJsonValidationErrors('name');

    roleApiRole($brand->getKey(), 'Crew');
    $this->postJson(apiUrl('roles'), ['name' => 'Crew', 'brand' => 'sxlan'], $headers)->assertStatus(422)->assertJsonValidationErrors('name');

    expect(Role::query()->where('brand_id', $brand->getKey())->count())->toBe(1)->and(roleApiAudited())->toBe([]);
});

it('replaces a role\'s name and capabilities, refuses a grant the token does not hold, and keeps what it already had', function (): void {
    ['secret' => $secret, 'brand' => $brand] = roleApiWorld();
    $headers = apiHeaders($secret);
    $role = roleApiRole($brand->getKey(), 'Crew', ['platform.view-media', 'platform.manage-media']);

    $this->putJson(apiUrl("roles/{$role->getKey()}"), ['name' => 'Crew+', 'permissions' => ['platform.view-media']], $headers)
        ->assertOk()->assertJsonPath('data.name', 'Crew+')->assertJsonPath('data.customized', true)->assertJsonPath('data.permissions', ['platform.view-media']);

    expect($role->fresh()->permissions()->pluck('name')->all())->toBe(['platform.view-media'])
        ->and(roleApiAudited())->toBe(['platform.role-updated']);

    $this->putJson(apiUrl("roles/{$role->getKey()}"), ['name' => 'Crew+', 'permissions' => ['platform.view-media', 'messaging.manage-message-templates']], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('permissions');

    expect($role->fresh()->permissions()->pluck('name')->all())->toBe(['platform.view-media']);
});

it('refuses to strip a capability the token does not hold from a role, and keeps one it does hold removable (R1)', function (): void {
    ['secret' => $secret, 'operator' => $operator] = roleApiWorld(['platform.manage-roles']);
    $headers = apiHeaders($secret);
    $admin = roleApiRole($operator->getKey(), 'Ops admin', ['platform.manage-roles', 'platform.manage-brands', 'platform.manage-operator']);

    $this->putJson(apiUrl("roles/{$admin->getKey()}"), ['name' => 'Ops admin', 'permissions' => []], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('permissions');
    // Renaming while keeping everything is no strip; dropping the one it holds is.
    $this->putJson(apiUrl("roles/{$admin->getKey()}"), ['name' => 'Ops admin 2', 'permissions' => ['platform.manage-roles', 'platform.manage-brands', 'platform.manage-operator']], $headers)->assertOk();
    $this->putJson(apiUrl("roles/{$admin->getKey()}"), ['name' => 'Ops admin 2', 'permissions' => ['platform.manage-brands', 'platform.manage-operator']], $headers)->assertOk();

    expect($admin->fresh()->permissions()->pluck('name')->sort()->values()->all())->toBe(['platform.manage-brands', 'platform.manage-operator']);

    // A token that holds all of it may strip it.
    [, , $allSecret] = roleApiAllCapabilitiesToken($operator);
    $this->putJson(apiUrl("roles/{$admin->getKey()}"), ['name' => 'Ops admin 2', 'permissions' => []], apiHeaders($allSecret))->assertOk();
});

it('refuses taking a stronger role from its holder, and the last Operator Admin from anyone (R2)', function (): void {
    ['secret' => $secret, 'operator' => $operator] = roleApiWorld(['platform.manage-roles']);
    $headers = apiHeaders($secret);
    $strong = roleApiRole($operator->getKey(), 'Ops admin', ['platform.manage-roles', 'platform.manage-brands']);
    $holder = User::factory()->create();
    roleApiGive($holder, $strong);

    $this->deleteJson(apiUrl("roles/{$strong->getKey()}/members/{$holder->getKey()}"), [], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('userId');
    expect($strong->users()->count())->toBe(1);

    app(MaterializeOperatorAdminRole::class)->handle($operator);
    $admin = Role::query()->where('brand_id', $operator->getKey())->where('default_key', MaterializeOperatorAdminRole::DEFAULT_KEY)->sole();
    [, , $allSecret] = roleApiAllCapabilitiesToken($operator);
    $first = User::factory()->create();
    $second = User::factory()->create();
    roleApiGive($first, $admin);
    roleApiGive($second, $admin);

    // Even a token that holds everything: with two holders one may go, the last one may not.
    $this->deleteJson(apiUrl("roles/{$admin->getKey()}/members/{$first->getKey()}?dryRun=true"), [], apiHeaders($allSecret))->assertNoContent();
    expect($admin->users()->count())->toBe(2);
    $this->deleteJson(apiUrl("roles/{$admin->getKey()}/members/{$first->getKey()}"), [], apiHeaders($allSecret))->assertNoContent();
    expect($admin->users()->count())->toBe(1);

    foreach (['', '?dryRun=true'] as $query) {
        $this->deleteJson(apiUrl("roles/{$admin->getKey()}/members/{$second->getKey()}{$query}"), [], apiHeaders($allSecret))
            ->assertStatus(422)->assertJsonValidationErrors('userId');
    }

    expect($admin->users()->count())->toBe(1);
});

it('gives a role to a person and takes it away, audited, and does nothing twice', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'token' => $token] = roleApiWorld();
    $headers = apiHeaders($secret);
    $role = roleApiRole($brand->getKey(), 'Crew', ['platform.view-media']);
    $user = User::factory()->create();

    $this->postJson(apiUrl("roles/{$role->getKey()}/members"), ['userId' => $user->getKey()], $headers)
        ->assertOk()->assertJsonPath('data.memberIds', [$user->getKey()]);
    $this->postJson(apiUrl("roles/{$role->getKey()}/members"), ['userId' => $user->getKey()], $headers)->assertOk();

    expect($role->users()->count())->toBe(1)->and(roleApiAudited())->toBe(['platform.role-assigned']);

    $entry = DB::table('audit_log_entries')->where('action', 'platform.role-assigned')->sole();
    expect($entry->actor_type)->toBe('api_token')->and($entry->actor_id)->toBe((string) $token->getKey());

    $this->deleteJson(apiUrl("roles/{$role->getKey()}/members/{$user->getKey()}"), [], $headers)->assertNoContent();
    $this->deleteJson(apiUrl("roles/{$role->getKey()}/members/{$user->getKey()}"), [], $headers)->assertNoContent();

    expect($role->users()->count())->toBe(0)->and(roleApiAudited())->toBe(['platform.role-assigned', 'platform.role-revoked']);
});

it('refuses to give Operator Admin, or any role stronger than the token, to anyone, and gives it to a token that holds all of it', function (): void {
    ['secret' => $secret, 'operator' => $operator] = roleApiWorld();
    $headers = apiHeaders($secret);
    app(MaterializeOperatorAdminRole::class)->handle($operator);
    $admin = Role::query()->where('brand_id', $operator->getKey())->where('default_key', MaterializeOperatorAdminRole::DEFAULT_KEY)->sole();
    $user = User::factory()->create();

    $this->postJson(apiUrl("roles/{$admin->getKey()}/members"), ['userId' => $user->getKey()], $headers)
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('userId');

    expect($admin->users()->count())->toBe(0);

    // A token that holds every capability the role grants may give it.
    [, , $allSecret] = roleApiAllCapabilitiesToken($operator);
    $this->postJson(apiUrl("roles/{$admin->getKey()}/members"), ['userId' => $user->getKey()], apiHeaders($allSecret))->assertOk();

    expect($admin->users()->count())->toBe(1);
});

/**
 * A second token holding every declared capability.
 *
 * @return array{0: Operator, 1: ApiToken, 2: string}
 */
function roleApiAllCapabilitiesToken(Operator $operator): array
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $names = app(PermissionCatalog::class)->all();

    foreach ($names as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Everything', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($names);
    $secret = ApiToken::newSecret();
    $token = ApiToken::factory()->withSecret($secret)->create(['operator_id' => $operator->getKey()]);
    $token->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return [$operator, $token, $secret];
}

it('never gives a role to an API token and never takes one from it', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'token' => $token] = roleApiWorld();
    $headers = apiHeaders($secret);
    $role = roleApiRole($brand->getKey(), 'Crew', ['platform.view-media']);
    $other = ApiToken::factory()->create(['operator_id' => $brand->operator_id]);

    // A token's id is no user row, so it is refused as a validation error.
    $this->postJson(apiUrl("roles/{$role->getKey()}/members"), ['userId' => $other->getKey()], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('userId');

    // Revoking by a token's id detaches nothing: the pivot is read for people only.
    $tokenRole = $token->roles()->first();
    $this->deleteJson(apiUrl("roles/{$tokenRole->getKey()}/members/{$token->getKey()}"), [], $headers)->assertNoContent();
    $teamKey = (string) config('permission.column_names.team_foreign_key');
    $roleOfBrand = roleApiRole($brand->getKey(), 'Held', ['platform.view-media']);
    DB::table('model_has_roles')->insert(['role_id' => $roleOfBrand->getKey(), 'model_type' => $token->getMorphClass(), 'model_id' => $token->getKey(), $teamKey => $brand->getKey()]);
    $this->deleteJson(apiUrl("roles/{$roleOfBrand->getKey()}/members/{$token->getKey()}"), [], $headers)->assertNoContent();

    expect(DB::table('model_has_roles')->where('model_id', $other->getKey())->count())->toBe(0)
        ->and(DB::table('model_has_roles')->where('role_id', $roleOfBrand->getKey())->where('model_id', $token->getKey())->exists())->toBeTrue()
        ->and(DB::table('model_has_roles')->where('role_id', $tokenRole->getKey())->where('model_id', $token->getKey())->exists())->toBeTrue()
        ->and(array_keys(array_filter(
            iterator_to_array(app('router')->getRoutes()),
            fn ($route): bool => str_starts_with($route->uri(), 'v1/roles') && str_contains($route->uri(), 'token'),
        )))->toBe([]);
});

it('searches the people a role can be given to and records it as a personal-data read', function (): void {
    ['secret' => $secret] = roleApiWorld();
    $headers = apiHeaders($secret);
    $user = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.test']);

    $this->getJson(apiUrl('roles/candidates?q=lovel'), $headers)->assertOk()
        ->assertJsonPath('data.users.0.id', $user->getKey())
        ->assertJsonPath('data.users.0.email', 'ada@example.test');
    $this->getJson(apiUrl('roles/candidates?q=a'), $headers)->assertOk()->assertJsonPath('data.users', []);

    expect(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->count())->toBe(2);
});

it('refuses every role endpoint to a token without the capability, including one that holds every brand-level capability', function (): void {
    // manage-roles is operator-only: a token holding all that a brand role may hold does not reach it.
    $brandLevel = array_values(array_diff(app(PermissionCatalog::class)->all(), app(PermissionCatalog::class)->operatorOnly()));
    ['secret' => $secret, 'brand' => $brand] = roleApiWorld($brandLevel);
    $headers = apiHeaders($secret);
    $role = roleApiRole($brand->getKey(), 'Crew');
    $user = User::factory()->create();

    $this->getJson(apiUrl('roles'), $headers)->assertForbidden();
    $this->getJson(apiUrl("roles/{$role->getKey()}"), $headers)->assertForbidden();
    $this->getJson(apiUrl('roles/candidates?q=ab'), $headers)->assertForbidden();
    $this->postJson(apiUrl('roles'), ['name' => 'X', 'brand' => 'sxlan'], $headers)->assertForbidden();
    $this->putJson(apiUrl("roles/{$role->getKey()}"), ['name' => 'X'], $headers)->assertForbidden();
    $this->postJson(apiUrl("roles/{$role->getKey()}/members"), ['userId' => $user->getKey()], $headers)->assertForbidden();
    $this->deleteJson(apiUrl("roles/{$role->getKey()}/members/{$user->getKey()}"), [], $headers)->assertForbidden();

    expect(roleApiAudited())->toBe([]);
});

/**
 * Plants a marker where spatie keeps its permission cache: any code that forgets the cache, or rebuilds
 * it from a transaction, removes it. The registrar is loaded first so the request itself never needs the store.
 */
function roleApiPlantCacheMarker(): array
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->getPermissions();
    $store = Cache::store(config('permission.cache.store') === 'default' ? null : config('permission.cache.store'));
    $store->put($registrar->cacheKey, 'marker', 600);

    return [$store, $registrar->cacheKey];
}

it('answers a dry run of a role write with the role as it would be, writes nothing and leaves the permission cache alone', function (): void {
    ['secret' => $secret, 'brand' => $brand] = roleApiWorld();
    $headers = apiHeaders($secret);
    $role = roleApiRole($brand->getKey(), 'Crew', ['platform.view-media']);
    $user = User::factory()->create();
    $permissionRows = PermissionModel::query()->count();
    $roleRows = Role::query()->count();
    [$store, $key] = roleApiPlantCacheMarker();
    $before = roleApiAudited();

    $created = $this->postJson(apiUrl('roles?dryRun=true'), ['name' => 'Library', 'brand' => 'sxlan', 'permissions' => ['platform.manage-media']], $headers)
        ->assertCreated()->assertHeader('Konventix-Dry-Run', 'true')
        ->assertJsonPath('data.name', 'Library')->assertJsonPath('data.teamId', $brand->getKey())->assertJsonPath('data.permissions', ['platform.manage-media']);

    $this->putJson(apiUrl("roles/{$role->getKey()}?dryRun=true"), ['name' => 'Crew+', 'permissions' => ['platform.manage-media']], $headers)
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')
        ->assertJsonPath('data.name', 'Crew+')->assertJsonPath('data.customized', true)->assertJsonPath('data.permissions', ['platform.manage-media']);

    $this->postJson(apiUrl("roles/{$role->getKey()}/members?dryRun=true"), ['userId' => $user->getKey()], $headers)
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.memberIds', [$user->getKey()]);

    $role->users()->attach($user->getKey(), [(string) config('permission.column_names.team_foreign_key') => $brand->getKey()]);
    $store->put($key, 'marker', 600);
    $this->deleteJson(apiUrl("roles/{$role->getKey()}/members/{$user->getKey()}?dryRun=true"), [], $headers)->assertNoContent()->assertHeader('Konventix-Dry-Run', 'true');

    expect($created->json('data.id'))->not->toBe('')
        ->and(Role::query()->count())->toBe($roleRows)
        ->and(PermissionModel::query()->count())->toBe($permissionRows)
        ->and($role->fresh()->name)->toBe('Crew')
        ->and($role->fresh()->customized_at)->toBeNull()
        ->and($role->fresh()->permissions()->pluck('name')->all())->toBe(['platform.view-media'])
        ->and($role->users()->count())->toBe(1)
        ->and(roleApiAudited())->toBe($before)
        // Nothing forgot the cache or rebuilt it from the dry run's transaction.
        ->and($store->get($key))->toBe('marker');
});

it('proves the marker would notice: a real role write forgets the permission cache', function (): void {
    ['secret' => $secret] = roleApiWorld();
    [$store, $key] = roleApiPlantCacheMarker();

    $this->postJson(apiUrl('roles'), ['name' => 'Real', 'permissions' => ['platform.manage-media']], apiHeaders($secret))->assertCreated();

    expect($store->get($key))->not->toBe('marker');
});

it('refuses in a dry run exactly what the real call refuses', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'operator' => $operator] = roleApiWorld();
    $headers = apiHeaders($secret);
    $role = roleApiRole($brand->getKey(), 'Crew', ['platform.view-media']);
    $held = roleApiRole($brand->getKey(), 'Strong', ['platform.view-media']);
    app(MaterializeOperatorAdminRole::class)->handle($operator);
    $admin = Role::query()->where('brand_id', $operator->getKey())->where('default_key', MaterializeOperatorAdminRole::DEFAULT_KEY)->sole();
    $user = User::factory()->create();
    roleApiRole($brand->getKey(), 'Taken');
    $strong = roleApiRole($brand->getKey(), 'Stronger', ['platform.view-media', 'messaging.manage-message-templates']);
    $holder = User::factory()->create();
    roleApiGive($holder, $strong);

    $cases = [
        ['POST', 'roles', ['name' => 'Mail', 'brand' => 'sxlan', 'permissions' => ['messaging.manage-message-templates']], 'permissions'],
        ['POST', 'roles', ['name' => 'Roles', 'brand' => 'sxlan', 'permissions' => ['platform.manage-roles']], 'permissions'],
        ['POST', 'roles', ['name' => 'Nope', 'brand' => 'sxlan', 'permissions' => ['no.such-thing']], 'permissions'],
        ['POST', 'roles', ['name' => 'Taken', 'brand' => 'sxlan'], 'name'],
        ['PUT', "roles/{$role->getKey()}", ['name' => 'Crew', 'permissions' => ['messaging.manage-message-templates']], 'permissions'],
        ['PUT', "roles/{$role->getKey()}", ['name' => 'Taken'], 'name'],
        ['POST', "roles/{$admin->getKey()}/members", ['userId' => $user->getKey()], 'userId'],
        ['PUT', "roles/{$strong->getKey()}", ['name' => 'Stronger', 'permissions' => []], 'permissions'],
        ['DELETE', "roles/{$strong->getKey()}/members/{$holder->getKey()}", [], 'userId'],
    ];

    foreach ($cases as [$method, $path, $body, $field]) {
        $real = $this->json($method, apiUrl($path), $body, $headers)->assertStatus(422)->assertJsonValidationErrors($field);
        $dry = $this->json($method, apiUrl($path.'?dryRun=true'), $body, $headers)->assertStatus(422)->assertJsonValidationErrors($field);

        expect($dry->json('errors'))->toBe($real->json('errors'));
    }

    // Not there for this token at all: 404, dry or not.
    $foreign = Role::query()->create(['name' => 'Theirs', 'guard_name' => 'web', 'brand_id' => Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()])->getKey()]);
    $this->putJson(apiUrl("roles/{$foreign->getKey()}?dryRun=true"), ['name' => 'Mine'], $headers)->assertNotFound();
    $this->postJson(apiUrl("roles/{$foreign->getKey()}/members?dryRun=true"), ['userId' => $user->getKey()], $headers)->assertNotFound();
    $this->postJson(apiUrl('roles?dryRun=true'), ['name' => 'Mine', 'brand' => 'foreign-brand'], $headers)->assertNotFound();

    expect($admin->users()->count())->toBe(0)->and($held->fresh()->name)->toBe('Strong')->and(roleApiAudited())->toBe([]);
});

it('refuses a dry run of a role write to a token without the capability', function (): void {
    ['secret' => $secret, 'brand' => $brand] = roleApiWorld(['platform.view-media']);
    $headers = apiHeaders($secret);
    $role = roleApiRole($brand->getKey(), 'Crew');
    $user = User::factory()->create();

    $this->postJson(apiUrl('roles?dryRun=true'), ['name' => 'X', 'brand' => 'sxlan'], $headers)->assertForbidden();
    $this->putJson(apiUrl("roles/{$role->getKey()}?dryRun=true"), ['name' => 'X'], $headers)->assertForbidden();
    $this->postJson(apiUrl("roles/{$role->getKey()}/members?dryRun=true"), ['userId' => $user->getKey()], $headers)->assertForbidden();
    $this->deleteJson(apiUrl("roles/{$role->getKey()}/members/{$user->getKey()}?dryRun=true"), [], $headers)->assertForbidden();
});
