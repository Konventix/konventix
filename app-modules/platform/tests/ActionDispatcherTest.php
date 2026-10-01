<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Event;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Authorization\Exceptions\MissingActor;
use Konventix\Platform\Events\ActionAuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Tests\Fixtures\Authorization\InvokableFixture;
use Konventix\Platform\Tests\Fixtures\Authorization\ModelsFixture;
use Konventix\Platform\Tests\Fixtures\Authorization\RenameBrandFixture;
use Spatie\Permission\PermissionRegistrar;

function platformDispatcherUser(array $permissions, ?string $teamId = null): User
{
    $operator = instanceOperator();
    $teamId ??= $operator->getKey();
    app(PermissionRegistrar::class)->setPermissionsTeamId($teamId);

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Fixture '.uniqid(), 'guard_name' => 'web', 'brand_id' => $teamId]);
    $role->givePermissionTo($permissions);
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

it('runs an authorized action and exposes the actor to it', function (): void {
    $user = platformDispatcherUser(['platform.view-brands']);
    $this->actingAs($user);

    expect(app(ActionDispatcher::class)->dispatch(InvokableFixture::class))->toBe((string) $user->getKey());
});

it('refuses without the capability and audits the denial', function (): void {
    Event::fake([ActionAuthorizationDenied::class]);
    $user = platformDispatcherUser(['platform.view-brands']);
    $this->actingAs($user);
    $brand = Brand::factory()->create(['operator_id' => instanceOperator()->getKey()]);

    expect(fn () => app(ActionDispatcher::class)->dispatch(RenameBrandFixture::class, $brand, 'x'))
        ->toThrow(AuthorizationDenied::class);

    Event::assertDispatched(ActionAuthorizationDenied::class, fn (ActionAuthorizationDenied $e): bool => $e->actionClass === RenameBrandFixture::class
        && $e->capability === 'platform.manage-brands'
        && $e->subjectId === $brand->getKey());
});

it('refuses when the row check says no', function (): void {
    $user = platformDispatcherUser(['platform.manage-brands']);
    $this->actingAs($user);
    $brand = Brand::factory()->create(['operator_id' => instanceOperator()->getKey()]);

    app(ActionDispatcher::class)->dispatch(RenameBrandFixture::class, $brand, 'forbidden-name');
})->throws(AuthorizationDenied::class);

it('answers 404 for a brand outside a resolved console scope', function (): void {
    $operator = instanceOperator();
    $own = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $foreign = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $user = platformDispatcherUser(['platform.manage-brands'], $own->getKey());
    $this->actingAs($user);
    app(ConsoleScope::class)->resolve($operator, $user);

    app(ActionDispatcher::class)->dispatch(RenameBrandFixture::class, $foreign, 'x');
})->throws(ModelNotFoundException::class);

it('lets a named system actor through without a principal', function (): void {
    $brand = Brand::factory()->create(['operator_id' => instanceOperator()->getKey()]);

    $renamed = app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(RenameBrandFixture::class, $brand, 'System');

    expect($renamed->name)->toBe('System');
});

it('refuses to run without any actor', function (): void {
    app(ActionDispatcher::class)->dispatch(InvokableFixture::class);
})->throws(MissingActor::class);

it('answers can() with the same checks, without auditing', function (): void {
    Event::fake([ActionAuthorizationDenied::class]);
    $user = platformDispatcherUser(['platform.view-brands']);
    $this->actingAs($user);
    $dispatcher = app(ActionDispatcher::class);
    $brand = Brand::factory()->create(['operator_id' => instanceOperator()->getKey()]);

    expect($dispatcher->can(InvokableFixture::class))->toBeTrue()
        ->and($dispatcher->can(RenameBrandFixture::class, $brand, 'x'))->toBeFalse();
    Event::assertNotDispatched(ActionAuthorizationDenied::class);
});

it('refuses a class that is not an AuthorizingAction', function (): void {
    app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(stdClass::class);
})->throws(InvalidArgumentException::class);

it('checks every model argument against the console scope, not just the first', function (): void {
    $operator = instanceOperator();
    $own = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $foreign = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $user = platformDispatcherUser(['platform.manage-brands'], $own->getKey());
    $this->actingAs($user);
    app(ConsoleScope::class)->resolve($operator, $user);
    $foreignPage = StaticPage::factory()->create(['brand_id' => $foreign->getKey()]);

    app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(ModelsFixture::class, $user, $foreignPage);
})->throws(ModelNotFoundException::class);

it('lets a brand-owned model inside the console scope pass', function (): void {
    $operator = instanceOperator();
    $own = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $user = platformDispatcherUser(['platform.manage-brands'], $own->getKey());
    $this->actingAs($user);
    app(ConsoleScope::class)->resolve($operator, $user);
    app(ConsoleScope::class)->activate($own->getKey());
    $ownPage = StaticPage::factory()->create(['brand_id' => $own->getKey()]);

    expect(app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(ModelsFixture::class, $user, $ownPage))->toBe(2);
});
