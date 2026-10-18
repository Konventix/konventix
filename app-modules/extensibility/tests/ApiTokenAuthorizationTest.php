<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Konventix\Extensibility\Actions\RevokeApiToken;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Extensibility\Queries\ApiTokensQuery;
use Konventix\Extensibility\Queries\AssignableTokenRolesQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 for the API token console: two Queries for the index, a row rule
 * on RevokeApiToken, and the nav entry that names the Query of its page.
 * Helpers are prefixed `tokenAuthz`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */

/**
 * A person of the instance's operator holding the given permissions through
 * one role; the permission team stays the operator's for the test.
 *
 * @param  list<string>  $permissions
 * @return array{0: User, 1: Role}
 */
function tokenAuthzPerson(array $permissions, string $roleName = 'Token Admin'): array
{
    $operator = instanceOperator();
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => $roleName, 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);
    $user = User::factory()->create();
    $user->assignRole($role);

    return [$user, $role];
}

it('lists the operator tokens through ApiTokensQuery and leaves the tokens of another operator out', function (): void {
    [$admin] = tokenAuthzPerson(['extensibility.manage-api-tokens']);
    $mine = ApiToken::factory()->create(['operator_id' => instanceOperator()->getKey()]);
    ApiToken::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
    $this->actingAs($admin);

    $ids = app(ActionDispatcher::class)->query(ApiTokensQuery::class, (string) instanceOperator()->getKey())->pluck('id')->all();

    expect($ids)->toBe([$mine->getKey()]);
});

it('refuses ApiTokensQuery without the token capability and logs it', function (): void {
    Log::spy();
    [$plain] = tokenAuthzPerson(['platform.access-admin'], 'Plain');
    $this->actingAs($plain);

    expect(fn () => app(ActionDispatcher::class)->query(ApiTokensQuery::class, (string) instanceOperator()->getKey()))
        ->toThrow(AuthorizationDenied::class);

    assertAuthorizationDeniedLogged(ApiTokensQuery::class);
});

it('offers only the roles the person holds, and every operator role to the system', function (): void {
    [$admin, $held] = tokenAuthzPerson(['extensibility.manage-api-tokens'], 'Held');
    $unheld = Role::query()->create(['name' => 'Unheld', 'guard_name' => 'web', 'brand_id' => instanceOperator()->getKey()]);
    $foreign = Role::query()->create(['name' => 'Foreign', 'guard_name' => 'web', 'brand_id' => Operator::factory()->create()->getKey()]);
    $operatorId = (string) instanceOperator()->getKey();
    $dispatcher = app(ActionDispatcher::class);
    $this->actingAs($admin);

    $asPerson = $dispatcher->query(AssignableTokenRolesQuery::class, $operatorId)->orderBy('name')->pluck('id')->all();
    $asSystem = $dispatcher->as(Actor::system('test'))->query(AssignableTokenRolesQuery::class, $operatorId)->orderBy('name')->pluck('id')->all();

    expect($asPerson)->toBe([$held->getKey()])
        ->and($asSystem)->toBe([$held->getKey(), $unheld->getKey()])
        ->and($asSystem)->not->toContain($foreign->getKey());
});

it('refuses AssignableTokenRolesQuery without the token capability', function (): void {
    [$plain] = tokenAuthzPerson(['platform.access-admin'], 'Plain');
    $this->actingAs($plain);

    app(ActionDispatcher::class)->query(AssignableTokenRolesQuery::class, (string) instanceOperator()->getKey());
})->throws(AuthorizationDenied::class);

it('refuses to revoke a token without the token capability', function (): void {
    $token = ApiToken::factory()->create(['operator_id' => instanceOperator()->getKey()]);

    extensibilityAssertDenied(RevokeApiToken::class, $token);

    expect($token->fresh()->revoked_at)->toBeNull();
});

it('revokes a token of the operator whose console it is', function (): void {
    [$admin] = tokenAuthzPerson(['extensibility.manage-api-tokens']);
    $token = ApiToken::factory()->create(['operator_id' => instanceOperator()->getKey()]);
    $this->actingAs($admin);
    app(ConsoleScope::class)->resolve(instanceOperator(), $admin);

    app(ActionDispatcher::class)->dispatch(RevokeApiToken::class, $token);

    expect($token->fresh()->revoked_at)->not->toBeNull();
});

it('refuses to revoke a token of another operator from a resolved console scope', function (): void {
    [$admin] = tokenAuthzPerson(['extensibility.manage-api-tokens']);
    $foreign = ApiToken::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
    $this->actingAs($admin);
    app(ConsoleScope::class)->resolve(instanceOperator(), $admin);

    expect(fn () => app(ActionDispatcher::class)->dispatch(RevokeApiToken::class, $foreign))->toThrow(AuthorizationDenied::class);

    expect($foreign->fresh()->revoked_at)->toBeNull();
});

it('lets a named system actor revoke any token', function (): void {
    $token = ApiToken::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);

    app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(RevokeApiToken::class, $token);

    expect($token->fresh()->revoked_at)->not->toBeNull();
});

it('registers the API tokens entry with ApiTokensQuery and no permission, shown only with the capability', function (): void {
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));
    /** @var NavigationItem $entry */
    $entry = collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'extensibility');
    [$holder] = tokenAuthzPerson(['extensibility.manage-api-tokens']);
    [$plain] = tokenAuthzPerson(['platform.access-admin'], 'Plain');

    expect($entry->query)->toBe(ApiTokensQuery::class)
        ->and($entry->permission)->toBeNull()
        ->and($entry->operatorLevel)->toBeTrue();

    $this->actingAs($holder);
    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeTrue();

    $this->actingAs($plain);
    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeFalse();
});
