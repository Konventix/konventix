<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\CreateRole;
use Konventix\Platform\Actions\UpdateRole;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission;
use Konventix\Platform\Models\Role;

/**
 * #695: a person grants only the capabilities they hold themselves; what a
 * role already has stays when an editor without it saves; a system actor
 * and the actor-less sync path are unconstrained.
 */
function heldGrantFixture(): array
{
    $operator = instanceOperator();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $editor = brandConsoleUser($brand, ['platform.access-admin', 'platform.manage-roles', 'platform.view-media']);
    platformConsoleSignIn($operator, $editor, (string) $brand->getKey());

    return [$brand, app(ActionDispatcher::class)];
}

it('refuses to grant a capability the editor does not hold', function (): void {
    [$brand, $dispatcher] = heldGrantFixture();
    $role = Role::query()->create(['name' => 'Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);

    expect(fn () => $dispatcher->dispatch(UpdateRole::class, $role, 'Crew', ['platform.access-admin', 'messaging.manage-message-templates']))
        ->toThrow(ValidationException::class, 'messaging.manage-message-templates');

    expect(fn () => $dispatcher->dispatch(CreateRole::class, (string) $brand->getKey(), 'New', ['messaging.manage-message-templates']))
        ->toThrow(ValidationException::class);

    expect($role->refresh()->permissions()->pluck('name')->all())->toBe([]);
});

it('grants a capability the editor holds', function (): void {
    [$brand, $dispatcher] = heldGrantFixture();
    $role = Role::query()->create(['name' => 'Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);

    $dispatcher->dispatch(UpdateRole::class, $role, 'Crew', ['platform.view-media']);

    expect($role->refresh()->permissions()->pluck('name')->all())->toBe(['platform.view-media']);
});

it('keeps a capability the role already has when an editor without it saves', function (): void {
    [$brand, $dispatcher] = heldGrantFixture();
    $role = Role::query()->create(['name' => 'Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    $role->givePermissionTo(Permission::query()->firstOrCreate(['name' => 'messaging.manage-message-templates', 'guard_name' => 'web']));

    $dispatcher->dispatch(UpdateRole::class, $role, 'Crew renamed', ['messaging.manage-message-templates', 'platform.view-media']);

    expect($role->refresh()->permissions()->pluck('name')->sort()->values()->all())
        ->toBe(['messaging.manage-message-templates', 'platform.view-media']);
});

it('does not constrain a system actor or a direct, actor-less write', function (): void {
    $brand = Brand::factory()->create();

    $viaSystem = app(ActionDispatcher::class)->as(Actor::system('test'))
        ->dispatch(CreateRole::class, (string) $brand->getKey(), 'By system', ['messaging.manage-message-templates']);
    $direct = app(CreateRole::class)->handle((string) $brand->getKey(), 'Direct', ['messaging.manage-message-templates']);

    expect($viaSystem->permissions()->pluck('name')->all())->toBe(['messaging.manage-message-templates'])
        ->and($direct->permissions()->pluck('name')->all())->toBe(['messaging.manage-message-templates']);
});

it('has a German and an English refusal', function (): void {
    foreach (['en', 'de'] as $locale) {
        app()->setLocale($locale);
        $text = __('You can only grant capabilities you hold yourself: :capabilities', ['capabilities' => 'x']);
        expect($text)->toContain('x');
        if ($locale === 'de') {
            expect($text)->toContain('selbst');
        }
    }
});
