<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Actions\CreateRole;
use Konventix\Platform\Actions\RevokeRoleFromUser;
use Konventix\Platform\Actions\UpdateRole;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Queries\RolesQuery;
use Spatie\Permission\PermissionRegistrar;

/**
 * Step-5 R50/R58: roles authorize on their Actions; the role list and the
 * finder stay inside the console scope (brands in reach, the operator team
 * for an operator user only); the console entry names its Query.
 */
function platformContentNavigationEntry(string $url): NavigationItem
{
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));

    return collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'platform' && $item->url === $url);
}

function platformContentRole(string $teamId): Role
{
    return Role::query()->create(['name' => 'R '.uniqid(), 'guard_name' => 'web', 'brand_id' => $teamId]);
}

it('refuses each role Action without its capability', function (string $action, Closure $arguments): void {
    platformAssertDenied($action, ...$arguments());
})->with([
    'create role' => [CreateRole::class, fn (): array => [(string) instanceOperator()->getKey(), 'X', []]],
    'update role' => [UpdateRole::class, fn (): array => [platformContentRole((string) instanceOperator()->getKey()), 'X', []]],
    'assign role' => [AssignRoleToUser::class, fn (): array => [platformContentRole((string) instanceOperator()->getKey()), (string) User::factory()->create()->getKey()]],
    'revoke role' => [RevokeRoleFromUser::class, fn (): array => [platformContentRole((string) instanceOperator()->getKey()), (string) User::factory()->create()->getKey()]],
]);

// The dispatcher's brand guard answers a role row out of reach with a 404
// (Task 1); the row rule of the Actions refuses a bare team id (create).
it('keeps the operator team out of a brand user\'s reach and in an operator user\'s', function (): void {
    $operator = instanceOperator();
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $sibling = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $ownRole = platformContentRole((string) $mine->getKey());
    $siblingRole = platformContentRole((string) $sibling->getKey());
    $operatorRole = platformContentRole((string) $operator->getKey());
    $dispatcher = app(ActionDispatcher::class);

    $brandUser = brandConsoleUser($mine, ['platform.access-admin', 'platform.manage-roles']);
    platformConsoleSignIn($operator, $brandUser, (string) $mine->getKey());

    expect($dispatcher->query(RolesQuery::class)->pluck('id')->all())
        ->toContain($ownRole->getKey())
        ->not->toContain($siblingRole->getKey(), $operatorRole->getKey());

    foreach ([$siblingRole, $operatorRole] as $foreign) {
        expect(fn () => $dispatcher->dispatch(UpdateRole::class, $foreign, 'X', []))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $dispatcher->dispatch(AssignRoleToUser::class, $foreign, (string) $brandUser->getKey()))->toThrow(ModelNotFoundException::class);
    }

    expect(fn () => $dispatcher->dispatch(CreateRole::class, (string) $operator->getKey(), 'Sneaky', []))
        ->toThrow(AuthorizationDenied::class);
});

it('lets an operator user reach the operator team and every brand', function (): void {
    $operator = instanceOperator();
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach (['platform.access-admin', 'platform.manage-roles'] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $adminRole = platformContentRole((string) $operator->getKey());
    $adminRole->givePermissionTo(['platform.access-admin', 'platform.manage-roles']);
    $admin = User::factory()->create();
    $admin->assignRole($adminRole);
    $registrar->setPermissionsTeamId(null);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $operatorRole = platformContentRole((string) $operator->getKey());
    $brandRole = platformContentRole((string) $brand->getKey());
    platformConsoleSignIn($operator, $admin);

    expect(app(ActionDispatcher::class)->query(RolesQuery::class)->pluck('id')->all())
        ->toContain($operatorRole->getKey(), $brandRole->getKey());
});

it('names the roles Query on the Roles entry and no permission', function (): void {
    $entry = platformContentNavigationEntry('/admin/roles');

    expect($entry->query)->toBe(RolesQuery::class)
        ->and($entry->permission)->toBeNull();
});
