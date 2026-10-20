<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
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
use Konventix\Platform\Tests\Fixtures\Authorization\QueryFixture;
use Konventix\Platform\Tests\Fixtures\Authorization\RenameBrandFixture;
use Mockery\Exception\InvalidCountException;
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

it('answers canQuery() from the capability alone, without auditing or logging', function (): void {
    Event::fake([ActionAuthorizationDenied::class]);
    Log::spy();
    $dispatcher = app(ActionDispatcher::class);

    $this->actingAs(platformDispatcherUser(['platform.view-brands']));
    expect($dispatcher->canQuery(QueryFixture::class))->toBeTrue();

    $this->actingAs(platformDispatcherUser(['platform.manage-brands']));
    expect($dispatcher->canQuery(QueryFixture::class))->toBeFalse();

    Event::assertNotDispatched(ActionAuthorizationDenied::class);
    Log::shouldNotHaveReceived('warning');
});

it('answers canQuery() false without any actor', function (): void {
    expect(app(ActionDispatcher::class)->canQuery(QueryFixture::class))->toBeFalse();
});

it('answers canQuery() for an explicit actor, signed in or not', function (): void {
    $dispatcher = app(ActionDispatcher::class);
    $holder = platformDispatcherUser(['platform.view-brands']);
    $other = platformDispatcherUser(['platform.manage-brands']);

    expect($dispatcher->as(Actor::fromPrincipal($holder))->canQuery(QueryFixture::class))->toBeTrue()
        ->and($dispatcher->as(Actor::fromPrincipal($other))->canQuery(QueryFixture::class))->toBeFalse()
        ->and($dispatcher->as(Actor::system('test'))->canQuery(QueryFixture::class))->toBeTrue();
});

it('refuses canQuery() for a class that is not a Query', function (): void {
    app(ActionDispatcher::class)->as(Actor::system('test'))->canQuery(stdClass::class);
})->throws(InvalidArgumentException::class);

it('logs a denied action as authorization.denied', function (): void {
    Log::spy();
    $user = platformDispatcherUser(['platform.view-brands']);
    $this->actingAs($user);
    $brand = Brand::factory()->create(['operator_id' => instanceOperator()->getKey()]);

    expect(fn () => app(ActionDispatcher::class)->dispatch(RenameBrandFixture::class, $brand, 'x'))
        ->toThrow(AuthorizationDenied::class);

    assertAuthorizationDeniedLogged(RenameBrandFixture::class);
    Log::shouldHaveReceived('warning')->with('authorization.denied', [
        'kind' => 'action',
        'class' => RenameBrandFixture::class,
        'capability' => 'platform.manage-brands',
        'actor_type' => 'user',
        'actor_id' => (string) $user->getKey(),
    ])->once();
});

it('logs a row refusal of a system actor under its name', function (): void {
    Log::spy();
    $brand = Brand::factory()->create(['operator_id' => instanceOperator()->getKey()]);

    expect(fn () => app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(RenameBrandFixture::class, $brand, 'forbidden-name'))
        ->toThrow(AuthorizationDenied::class);

    Log::shouldHaveReceived('warning')->with('authorization.denied', [
        'kind' => 'action',
        'class' => RenameBrandFixture::class,
        'capability' => 'platform.manage-brands',
        'actor_type' => 'system',
        'actor_id' => 'test',
    ])->once();
});

it('logs a denied query, without an audit event', function (): void {
    Event::fake([ActionAuthorizationDenied::class]);
    Log::spy();
    $user = platformDispatcherUser(['platform.manage-brands']);
    $this->actingAs($user);

    expect(fn () => app(ActionDispatcher::class)->query(QueryFixture::class))->toThrow(AuthorizationDenied::class);

    assertAuthorizationDeniedLogged(QueryFixture::class);
    Log::shouldHaveReceived('warning')->with('authorization.denied', [
        'kind' => 'query',
        'class' => QueryFixture::class,
        'capability' => 'platform.view-brands',
        'actor_type' => 'user',
        'actor_id' => (string) $user->getKey(),
    ])->once();
    Event::assertNotDispatched(ActionAuthorizationDenied::class);
});

it('logs nothing for an allowed action, an allowed query or a can() check', function (): void {
    Log::spy();
    $this->actingAs(platformDispatcherUser(['platform.view-brands']));
    $dispatcher = app(ActionDispatcher::class);
    $brand = Brand::factory()->create(['operator_id' => instanceOperator()->getKey()]);

    $dispatcher->dispatch(InvokableFixture::class);
    $dispatcher->query(QueryFixture::class);
    $dispatcher->can(RenameBrandFixture::class, $brand, 'x');

    Log::shouldNotHaveReceived('warning');
});

it('fails the denial-log helper when no record was written', function (): void {
    Log::spy();

    expect(fn () => assertAuthorizationDeniedLogged(QueryFixture::class))->toThrow(InvalidCountException::class);
});

it('lets an operator user reach an operator-team row and answers 404 to a brand user (step-5 R50)', function (): void {
    $operator = instanceOperator();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $operatorRole = Role::query()->create([
        'name' => 'Operator team '.uniqid(),
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);

    $operatorUser = platformDispatcherUser(['platform.manage-roles']);
    $this->actingAs($operatorUser);
    app(ConsoleScope::class)->resolve($operator, $operatorUser);

    expect(app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(ModelsFixture::class, $operatorRole))->toBe(1);

    app()->forgetScopedInstances();
    $brandUser = platformDispatcherUser(['platform.manage-roles'], $brand->getKey());
    $this->actingAs($brandUser);
    app(ConsoleScope::class)->resolve($operator, $brandUser);
    app(ConsoleScope::class)->activate($brand->getKey());

    expect(fn () => app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(ModelsFixture::class, $operatorRole))
        ->toThrow(ModelNotFoundException::class);
});

it('still lets a row without a brand pass the guard for a brand user', function (): void {
    $operator = instanceOperator();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $brandUser = platformDispatcherUser(['platform.manage-roles'], $brand->getKey());
    $this->actingAs($brandUser);
    app(ConsoleScope::class)->resolve($operator, $brandUser);
    app(ConsoleScope::class)->activate($brand->getKey());

    expect(app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(ModelsFixture::class, $brandUser))->toBe(1);
});
