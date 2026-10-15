<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\SaveRole;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Permissions\PermissionCatalog;

it('marks the operator-only cases across modules', function (): void {
    $marked = app(PermissionCatalog::class)->operatorOnly();

    expect($marked)->toContain(
        'platform.manage-operator', 'platform.view-cross-brand', 'platform.view-request-log',
        'platform.view-diagnostics', 'platform.manage-brands', 'platform.manage-brand-domains',
        'platform.manage-module-activation', 'platform.manage-storage-settings', 'platform.manage-roles', 'platform.manage-theme-catalogue',
        'commerce.manage-settlement-account', 'commerce.export-bookkeeping',
        'compliance.view-audit-log', 'compliance.view-subject-requests', 'compliance.handle-subject-requests',
        'compliance.download-subject-export',
        'identity.manage-users', 'identity.lock-user', 'identity.unlock-user', 'identity.reset-user-two-factor',
        'identity.view-user-sessions', 'identity.revoke-user-sessions', 'identity.manage-social-providers',
        'identity.impersonate-user',
        'game-ops.manage-connections', 'support.manage-escalation',
    )->not->toContain('platform.access-admin', 'identity.view-users', 'platform.view-brands');

    expect(app(PermissionCatalog::class)->forBrandRoles())->not->toContain('platform.manage-operator');
});

it('refuses an operator-only capability on a brand role', function (): void {
    $brand = Brand::factory()->create(['slug' => 'oo-brand']);

    expect(fn () => app(SaveRole::class)->create($brand->getKey(), 'Sneaky', ['platform.manage-operator']))
        ->toThrow(ValidationException::class);
});

it('allows an operator-only capability on an operator role', function (): void {
    $operator = Operator::factory()->create();

    $role = app(SaveRole::class)->create($operator->getKey(), 'Ops', ['platform.manage-operator']);

    expect($role->hasPermissionTo('platform.manage-operator'))->toBeTrue();
});

it('refuses an operator-only capability when updating a brand role', function (): void {
    $brand = Brand::factory()->create(['slug' => 'oo-update']);
    $role = app(SaveRole::class)->create($brand->getKey(), 'Crew', ['platform.access-admin']);

    expect(fn () => app(SaveRole::class)->update($role, 'Crew', ['platform.access-admin', 'platform.manage-operator']))
        ->toThrow(ValidationException::class);

    expect($role->refresh()->permissions()->pluck('name')->all())->toBe(['platform.access-admin']);
});
