<?php

declare(strict_types=1);

use Konventix\GameOps\Enums\Permission;
use Konventix\Platform\Actions\UpdateBrandModules;
use Konventix\Platform\Models\Role;

/**
 * The module's footing (GameOps design §10, §12): five capabilities, one
 * starting role, the tunables of §6 in `config/game-ops.php`, and a queue a
 * Horizon supervisor actually works.
 */
it('declares the five capabilities of design §10 and spec B12', function (): void {
    expect(array_map(static fn (Permission $case): string => $case->value, Permission::cases()))->toBe([
        'game-ops.manage-catalogue',
        'game-ops.manage-connections',
        'game-ops.manage-servers',
        'game-ops.view-sessions',
        'game-ops.operate-sessions',
    ]);
});

it('materialises GameOps Operator with every brand-grantable capability when the module is switched on', function (): void {
    $brand = $this->withBrand();

    app(UpdateBrandModules::class)->handle($brand, ['game-ops' => true]);

    $role = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'game-ops.operator')->firstOrFail();

    // Derivation: the GameOps capabilities minus the operator-only
    // `manage-connections` (final review M1), plus the
    // `platform.access-admin` Platform appends to every brand default
    // (ADR-0045, amendment 2026-09-25), sorted as strings. `manage-servers`
    // (B12) is brand-grantable and in the role.
    expect($role->name)->toBe('GameOps Operator')
        ->and($role->permissions->pluck('name')->sort()->values()->all())->toBe([
            'game-ops.manage-catalogue',
            'game-ops.manage-servers',
            'game-ops.operate-sessions',
            'game-ops.view-sessions',
            'platform.access-admin',
        ]);
});

it('gives an existing, untouched GameOps Operator the server catalogue on the next permissions:sync, and leaves a customised one alone', function (): void {
    $brand = $this->withBrand();
    app(UpdateBrandModules::class)->handle($brand, ['game-ops' => true]);

    // The role as 0.20.x materialised it: no `manage-servers`.
    $role = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'game-ops.operator')->firstOrFail();
    $role->revokePermissionTo('game-ops.manage-servers');

    expect($role->refresh()->hasPermissionTo('game-ops.manage-servers'))->toBeFalse();

    $this->artisan('permissions:sync')->assertSuccessful();

    expect($role->refresh()->hasPermissionTo('game-ops.manage-servers'))->toBeTrue();

    // An operator who edited the role keeps exactly what they chose (ADR-0045).
    $role->revokePermissionTo('game-ops.manage-servers');
    $role->forceFill(['customized_at' => now()])->save();

    $this->artisan('permissions:sync')->assertSuccessful();

    expect($role->refresh()->hasPermissionTo('game-ops.manage-servers'))->toBeFalse();
});

it('ships the tunables of design §6 with their spec defaults', function (): void {
    expect(config('game-ops.queue'))->toBe('game-ops')
        ->and(config('game-ops.unhealthy_after_minutes'))->toBe(10)
        ->and(config('game-ops.reclaim_after_minutes'))->toBe(30)
        ->and(config('game-ops.renew_below_minutes'))->toBe(30)
        ->and(config('game-ops.acquire_retries'))->toBe(2)
        ->and(config('game-ops.acquire_retry_delays'))->toBe([30, 120])
        ->and(config('game-ops.http_timeout'))->toBe(10)
        ->and(config('game-ops.template_cache_seconds'))->toBe(600)
        ->and(config('game-ops.receipt_retention_days'))->toBe(7);
});

it('works the game-ops queue with a supervisor that finishes before Redis retries the job', function (): void {
    expect(config('horizon.defaults.game-ops.queue'))->toBe(['game-ops'])
        ->and(config('horizon.defaults.game-ops.timeout'))->toBe(60)
        ->and(config('horizon.defaults.game-ops.timeout'))->toBeLessThan(config('queue.connections.redis.retry_after'))
        ->and(config('horizon.environments.production.game-ops.maxProcesses'))->toBe(2)
        ->and(config('horizon.environments.local.game-ops.maxProcesses'))->toBe(1)
        // `*` read by key: dot notation would treat it as a wildcard.
        ->and(config('horizon.environments')['*']['game-ops']['maxProcesses'])->toBe(1)
        // Read as text: a module's tests may not reference the host's `App\*`
        // layer (tests/Unit/ArchitectureTest.php).
        ->and(file_get_contents(base_path('app/Providers/ObservabilityServiceProvider.php')))
        ->toMatch("/const array QUEUES = \\[[^\\]]*'game-ops'/");
});
