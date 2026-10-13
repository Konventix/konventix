<?php

declare(strict_types=1);

use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandStorageSetting;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleShellCache;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Storage\MediaOrigins;

function consoleShellOperator(): array
{
    $operator = Operator::factory()->create();
    $brand = Brand::factory()->for($operator)->create();
    app(OperatorContext::class)->set($operator);
    app(ConsoleScope::class)->resolve($operator, null);

    return [$operator, $brand];
}

it('caches event lists per operator and drops them on a bump', function (): void {
    [$operator, $brand] = consoleShellOperator();
    $calls = 0;
    $sources = new ConsoleEventSources;
    $sources->add(function () use (&$calls, $brand): array {
        $calls++;

        return [['id' => 'e1', 'name' => 'One', 'brandId' => (string) $brand->getKey()]];
    });

    $sources->eventsFor(null);
    $sources->eventsFor(null);
    expect($calls)->toBe(1);

    app(ConsoleShellCache::class)->bumpForBrand((string) $brand->getKey());
    $sources->eventsFor(null);
    expect($calls)->toBe(2);
});

it('filters events of foreign brands after the cache', function (): void {
    [$operator, $brand] = consoleShellOperator();
    $foreign = Brand::factory()->create();
    $sources = new ConsoleEventSources;
    $sources->add(fn (): array => [
        ['id' => 'mine', 'name' => 'Mine', 'brandId' => (string) $brand->getKey()],
        ['id' => 'theirs', 'name' => 'Theirs', 'brandId' => (string) $foreign->getKey()],
    ]);

    expect(array_column($sources->eventsFor(null), 'id'))->toBe(['mine']);
    expect(array_column($sources->eventsFor(null), 'id'))->toBe(['mine']);
});

it('stays live without an operator in context', function (): void {
    $calls = 0;
    $sources = new ConsoleEventSources;
    $sources->add(function () use (&$calls): array {
        $calls++;

        return [];
    });
    $sources->eventsFor(null);
    $sources->eventsFor(null);
    expect($calls)->toBe(2);
});

it('caches the multi-brand CSP origins per operator and follows a storage change', function (): void {
    [$operator, $brandA] = consoleShellOperator();
    $brandB = Brand::factory()->for($operator)->create();
    app(ConsoleScope::class)->resolve($operator, null);
    app(BrandContext::class)->set($brandB);
    $setting = BrandStorageSetting::factory()->create(['url' => 'https://cdn-one.example/media']);
    app(BrandContext::class)->forget();

    expect(app(MediaOrigins::class)->forRequest())->toContain('https://cdn-one.example');

    $setting->update(['url' => 'https://cdn-two.example/media']);
    app()->forgetScopedInstances();
    app(OperatorContext::class)->set($operator);
    app(ConsoleScope::class)->resolve($operator, null);

    expect(app(MediaOrigins::class)->forRequest())->toContain('https://cdn-two.example')->not->toContain('https://cdn-one.example');
});
