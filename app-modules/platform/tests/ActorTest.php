<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

it('builds a user actor that answers capabilities under the current team', function (): void {
    $operator = instanceOperator();
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    PermissionModel::query()->firstOrCreate(['name' => 'platform.view-brands', 'guard_name' => 'web']);
    $role = Role::query()->create(['name' => 'Viewer', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo('platform.view-brands');
    $user = User::factory()->create();
    $user->assignRole($role);

    $actor = Actor::fromPrincipal($user);

    expect($actor->type)->toBe(ActorType::User)
        ->and($actor->id)->toBe((string) $user->getKey())
        ->and($actor->can(Permission::ViewBrands))->toBeTrue()
        ->and($actor->can(Permission::ManageBrands))->toBeFalse()
        ->and($actor->onBehalfOfUserId())->toBeNull();
});

it('builds a named system actor that may do anything', function (): void {
    $actor = Actor::system('eventula-import');

    expect($actor->type)->toBe(ActorType::System)
        ->and($actor->id)->toBe('eventula-import')
        ->and($actor->can(Permission::ManageOperator))->toBeTrue();
});

it('refuses an empty system name', function (): void {
    Actor::system('  ');
})->throws(InvalidArgumentException::class);

it('restores the previous actor after runAs, also when the callback throws', function (): void {
    $context = app(ActorContext::class);
    $outer = Actor::system('outer');
    $inner = Actor::system('inner');

    $context->runAs($outer, function () use ($context, $inner): void {
        try {
            $context->runAs($inner, fn () => throw new RuntimeException('boom'));
        } catch (RuntimeException) {
        }

        expect($context->current()?->id)->toBe('outer');
    });

    expect($context->current())->toBeNull();
});
