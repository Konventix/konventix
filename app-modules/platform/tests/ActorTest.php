<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\ActsOnBehalfOfUser;
use Konventix\Platform\Authorization\Capability;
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

it('grants Authenticated to every user actor and to a system actor, without any role', function (): void {
    $user = User::factory()->create();

    expect(Actor::fromPrincipal($user)->can(Capability::Authenticated))->toBeTrue()
        ->and(Actor::fromPrincipal($user)->can('platform.authenticated'))->toBeTrue()
        ->and(Actor::system('community:test')->can(Capability::Authenticated))->toBeTrue()
        // Still nothing else: Authenticated is not a wildcard.
        ->and(Actor::fromPrincipal($user)->can(Permission::ViewBrands))->toBeFalse();
});

it('does not grant Authenticated to an API token (spec D2)', function (): void {
    // A token that would answer yes to every ability: only the explicit
    // Authenticated rule keeps it out.
    $token = new class(['id' => 'token-1']) extends GenericUser implements ActsOnBehalfOfUser, Authorizable
    {
        public function can($abilities, $arguments = []): bool
        {
            return true;
        }

        public function actorType(): ActorType
        {
            return ActorType::ApiToken;
        }

        public function onBehalfOfUserId(): ?string
        {
            return null;
        }
    };

    expect(Actor::fromPrincipal($token)->can(Permission::ViewBrands))->toBeTrue()
        ->and(Actor::fromPrincipal($token)->can(Capability::Authenticated))->toBeFalse()
        // The opt-in capability of #737 lets it through the capability check only.
        ->and(Actor::fromPrincipal($token)->can(Capability::AuthenticatedOrToken))->toBeTrue()
        ->and(Actor::system('x')->can(Capability::AuthenticatedOrToken))->toBeTrue();
});
