<?php

declare(strict_types=1);

use Konventix\Extensibility\Models\ApiToken;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function tokenConsoleAdmin(): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.tokens.test'])->save();
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());

    foreach (['platform.access-admin', 'extensibility.manage-api-tokens'] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Operator Admin', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo(['platform.access-admin', 'extensibility.manage-api-tokens']);
    $admin = User::factory()->create();
    $admin->assignRole($role);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    return [$operator, $admin, $role];
}

it('lists tokens without their hash and shows a new secret exactly once', function (): void {
    [, $admin, $role] = tokenConsoleAdmin();

    $this->actingAs($admin)
        ->post('https://admin.tokens.test/admin/settings/api-tokens', ['name' => 'eventula', 'roleIds' => [$role->getKey()], 'expiresAt' => null])
        ->assertRedirect();

    $first = $this->actingAs($admin)->get('https://admin.tokens.test/admin/settings/api-tokens');
    $first->assertInertia(fn ($page) => $page->component('admin/api-tokens/Index')
        ->where('issuedSecret', fn ($s) => str_starts_with((string) $s, 'kvx_'))
        ->where('tokens.0.name', 'eventula')
        ->where('tokens.0.roles.0', 'Operator Admin')
        ->where('tokens.0.status', 'active')
        ->missing('tokens.0.tokenHash'));

    $this->actingAs($admin)->get('https://admin.tokens.test/admin/settings/api-tokens')
        ->assertInertia(fn ($page) => $page->where('issuedSecret', null));
});

it('refuses an expiry in the past and creates no token', function (): void {
    [, $admin, $role] = tokenConsoleAdmin();

    $this->actingAs($admin)
        ->post('https://admin.tokens.test/admin/settings/api-tokens', ['name' => 'late', 'roleIds' => [$role->getKey()], 'expiresAt' => now()->subDay()->toIso8601String()])
        ->assertSessionHasErrors('expiresAt');

    expect(ApiToken::query()->count())->toBe(0);
});

it('changes the roles of a token', function (): void {
    [$operator, $admin, $role] = tokenConsoleAdmin();
    $token = ApiToken::factory()->create(['operator_id' => $operator->getKey()]);

    $this->actingAs($admin)
        ->put('https://admin.tokens.test/admin/settings/api-tokens/'.$token->id.'/roles', ['roleIds' => [$role->getKey()]])
        ->assertRedirect();

    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    expect($token->fresh()->roles()->pluck('id')->all())->toBe([$role->getKey()]);
});

it('revokes a token', function (): void {
    [$operator, $admin] = tokenConsoleAdmin();
    $token = ApiToken::factory()->create(['operator_id' => $operator->getKey()]);

    $this->actingAs($admin)->delete('https://admin.tokens.test/admin/settings/api-tokens/'.$token->id)->assertRedirect();

    expect($token->fresh()->revoked_at)->not->toBeNull();
});

it('is closed to an admin without the token capability', function (): void {
    [$operator] = tokenConsoleAdmin();
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    $plain = Role::query()->create(['name' => 'Plain', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $plain->givePermissionTo('platform.access-admin');
    $user = User::factory()->create();
    $user->assignRole($plain);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->actingAs($user)->get('https://admin.tokens.test/admin/settings/api-tokens')->assertForbidden();
});

it('stores a date expiry a few days out as chosen', function (): void {
    [, $admin, $role] = tokenConsoleAdmin();
    $at = now()->addDays(3)->startOfSecond();

    $this->actingAs($admin)
        ->post('https://admin.tokens.test/admin/settings/api-tokens', ['name' => 'short', 'roleIds' => [$role->getKey()], 'expiresAt' => $at->toIso8601String()])
        ->assertRedirect();

    expect(ApiToken::query()->firstOrFail()->expires_at->equalTo($at))->toBeTrue();
});

it('answers 404 for a token of another operator', function (): void {
    [, $admin] = tokenConsoleAdmin();
    $other = ApiToken::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);

    $this->actingAs($admin)->delete('https://admin.tokens.test/admin/settings/api-tokens/'.$other->id)->assertNotFound();
    $this->actingAs($admin)->put('https://admin.tokens.test/admin/settings/api-tokens/'.$other->id.'/roles', ['roleIds' => []])->assertNotFound();

    expect($other->fresh()->revoked_at)->toBeNull();
});

it('keeps a role the viewer does not hold but refuses to add one', function (): void {
    [$operator, $admin, $role] = tokenConsoleAdmin();
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $unheld = Role::query()->create(['name' => 'Unheld', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $token = ApiToken::factory()->create(['operator_id' => $operator->getKey()]);
    $token->assignRole($unheld);
    $registrar->setPermissionsTeamId(null);
    $url = 'https://admin.tokens.test/admin/settings/api-tokens/'.$token->id.'/roles';

    // Keeping the unheld role while adding a held one works.
    $this->actingAs($admin)->put($url, ['roleIds' => [$unheld->getKey(), $role->getKey()]])->assertRedirect();
    $registrar->setPermissionsTeamId($operator->getKey());
    expect($token->fresh()->roles()->pluck('id')->sort()->values()->all())->toBe(collect([$unheld->getKey(), $role->getKey()])->sort()->values()->all());

    // Adding an unheld role to another token is refused.
    $other = ApiToken::factory()->create(['operator_id' => $operator->getKey()]);
    $registrar->setPermissionsTeamId(null);
    $this->actingAs($admin)->put('https://admin.tokens.test/admin/settings/api-tokens/'.$other->id.'/roles', ['roleIds' => [$unheld->getKey()]])->assertForbidden();
});

it('refuses a name already used by a live token but frees it after revocation', function (): void {
    [$operator, $admin, $role] = tokenConsoleAdmin();
    $url = 'https://admin.tokens.test/admin/settings/api-tokens';
    $body = ['name' => 'eventula', 'roleIds' => [$role->getKey()], 'expiresAt' => null];

    $this->actingAs($admin)->post($url, $body)->assertSessionHasNoErrors();
    $this->actingAs($admin)->post($url, $body)->assertSessionHasErrors('name');
    expect(ApiToken::query()->count())->toBe(1);

    ApiToken::query()->update(['revoked_at' => now()]);
    $this->actingAs($admin)->post($url, $body)->assertSessionHasNoErrors();
    expect(ApiToken::query()->count())->toBe(2);
});

it('answers 422, not 500, for nested or non-string role ids', function (): void {
    [$operator, $admin, $role] = tokenConsoleAdmin();
    $token = ApiToken::factory()->create(['operator_id' => $operator->getKey()]);

    $this->actingAs($admin)->postJson('https://admin.tokens.test/admin/settings/api-tokens', ['name' => 'x', 'roleIds' => [[$role->getKey()]], 'expiresAt' => null])
        ->assertStatus(422)->assertJsonValidationErrors('roleIds.0');
    $this->actingAs($admin)->putJson('https://admin.tokens.test/admin/settings/api-tokens/'.$token->id.'/roles', ['roleIds' => [['a']]])
        ->assertStatus(422)->assertJsonValidationErrors('roleIds.0');
    expect(ApiToken::query()->count())->toBe(1);
});

it('answers 422, not 500, when role ids are missing', function (): void {
    [, $admin] = tokenConsoleAdmin();

    $this->actingAs($admin)->postJson('https://admin.tokens.test/admin/settings/api-tokens', ['name' => 'x', 'expiresAt' => null])
        ->assertStatus(422)->assertJsonValidationErrors('roleIds');
    expect(ApiToken::query()->count())->toBe(0);
});
