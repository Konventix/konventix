<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Platform\Operators\ConsoleSelectionClass;

/**
 * D-SEL-02: every admin page belongs to exactly one selection class. A new
 * admin controller without the attribute fails here. Vendor controllers
 * (Spatie's health page) are not ours to classify.
 */
it('classifies every admin controller', function (): void {
    $missing = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->getName() ?? '', 'admin.') && in_array('GET', $route->methods(), true))
        ->map(fn ($route) => $route->getControllerClass())
        ->filter()
        ->unique()
        ->filter(fn (string $class) => str_starts_with($class, 'Konventix\\'))
        ->reject(fn (string $class) => (new ReflectionClass($class))->getAttributes(ConsoleSelectionClass::class) !== [])
        ->values()
        ->all();

    expect($missing)->toBe([]);
});
