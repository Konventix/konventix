<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Konventix\Identity\Providers\IdentityServiceProvider;

/**
 * #794: the provider's `booted` walk adds middleware by route name. A route
 * without a name (`/up`, `broadcasting/auth`) was looked up as
 * `$additions[null]`, which PHP 8.5 reports as a deprecation on every boot,
 * once per unnamed route; each one was logged and counted in Redis.
 */
function identityRouteAdjustmentDeprecations(Closure $walk): array
{
    $deprecations = [];

    set_error_handler(function (int $level, string $message) use (&$deprecations): bool {
        $deprecations[] = $message;

        return true;
    }, E_DEPRECATED | E_USER_DEPRECATED);

    try {
        $walk();
    } finally {
        restore_error_handler();
    }

    return $deprecations;
}

it('leaves a route without a name alone and raises no deprecation', function (): void {
    $unnamed = new Route(['GET'], 'up', fn () => 'ok');

    $deprecations = identityRouteAdjustmentDeprecations(
        fn () => IdentityServiceProvider::adjustRoute($unnamed, ['two-factor.login' => ['extra']], 'guest:web', ['password.reset']),
    );

    expect($deprecations)->toBe([])
        ->and($unnamed->middleware())->toBe([]);
});

it('still adds middleware by name and opens the reset form to a signed-in person', function (): void {
    $named = (new Route(['GET'], 'two-factor-challenge', fn () => 'ok'))->name('two-factor.login');
    $reset = (new Route(['GET'], 'reset-password/{token}', fn () => 'ok'))->name('password.reset')->middleware(['web', 'guest:web']);

    $deprecations = identityRouteAdjustmentDeprecations(function () use ($named, $reset): void {
        IdentityServiceProvider::adjustRoute($named, ['two-factor.login' => ['extra']], 'guest:web', ['password.reset']);
        IdentityServiceProvider::adjustRoute($reset, [], 'guest:web', ['password.reset']);
    });

    expect($deprecations)->toBe([])
        ->and($named->middleware())->toBe(['extra'])
        ->and($reset->middleware())->toBe(['web']);
});

it('walks the application routes without a deprecation, unnamed ones included', function (): void {
    $routes = app('router')->getRoutes()->getRoutes();

    expect(collect($routes)->contains(fn (Route $route): bool => $route->getName() === null))->toBeTrue();

    $deprecations = identityRouteAdjustmentDeprecations(function () use ($routes): void {
        foreach ($routes as $route) {
            // Clones, so the walk does not stack middleware on the live routes a second time.
            IdentityServiceProvider::adjustRoute(clone $route, [], 'guest:web', ['password.reset', 'password.update']);
        }
    });

    expect($deprecations)->toBe([]);
});
