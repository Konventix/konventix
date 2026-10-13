<?php

declare(strict_types=1);

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\BrandFeatures;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    config(['cache.stores.brand-features' => ['driver' => 'array', 'serialize' => true], 'cache.brand_store' => 'brand-features']);
});

it('answers every later feature check of a brand from one cached map', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $gate = app(ModuleGate::class);

    queryBudgetQueries(function () use ($brand, $gate): void {
        $this->withBrand($brand);
        $gate->isActive('community');
    });

    $queries = queryBudgetQueries(function () use ($gate, $brand): void {
        $this->withBrand($brand);

        expect($gate->isActive('community'))->toBeTrue()
            ->and($gate->isActiveForBrand('community', (string) $brand->getKey()))->toBeTrue()
            ->and(app(BrandFeatures::class)->active($brand, 'commerce:waiting-room'))->toBeFalse();
    });

    expect(implode("\n", $queries))->not->toContain('"features"');
});

it('shows an activation and a deactivation on the next check, in the same request too', function (): void {
    $brand = $this->withBrand();
    $isOn = fn (): bool => app(BrandFeatures::class)->active($brand, 'commerce:waiting-room');

    app()->forgetScopedInstances();
    expect($isOn())->toBeFalse();

    Feature::for($brand)->activate('commerce:waiting-room');
    expect($isOn())->toBeTrue();

    app()->forgetScopedInstances();
    Feature::flushCache();
    expect($isOn())->toBeTrue();

    Feature::for($brand)->deactivate('commerce:waiting-room');
    app()->forgetScopedInstances();
    Feature::flushCache();
    expect($isOn())->toBeFalse();
});

it('keeps brands apart', function (): void {
    $one = $this->withBrand();
    $two = Brand::factory()->create();
    Feature::for($one)->activate('commerce:waiting-room');

    app()->forgetScopedInstances();
    Feature::flushCache();

    expect(app(BrandFeatures::class)->active($one, 'commerce:waiting-room'))->toBeTrue()
        ->and(app(BrandFeatures::class)->active($two, 'commerce:waiting-room'))->toBeFalse();
});

it('falls back to Pennant for a feature the cached map was built without', function (): void {
    $brand = $this->withBrand();
    app(BrandFeatures::class)->map($brand);

    Feature::define('platform:defined-late', fn (): bool => true);

    expect(app(BrandFeatures::class)->active($brand, 'platform:defined-late'))->toBeTrue();
});

it('rebuilds the map after a global activation', function (): void {
    $brand = $this->withBrand();
    expect(app(BrandFeatures::class)->active($brand, 'commerce:waiting-room'))->toBeFalse();

    Feature::activateForEveryone('commerce:waiting-room');
    app()->forgetScopedInstances();
    Feature::flushCache();

    expect(app(BrandFeatures::class)->active($brand, 'commerce:waiting-room'))->toBeTrue();
});

it('shows a forget and a purge on the next check, the way the console toggles reach other requests', function (): void {
    $brand = $this->withBrand();
    $isOn = fn (): bool => app(BrandFeatures::class)->active($brand, 'commerce:waiting-room');

    Feature::for($brand)->activate('commerce:waiting-room');
    expect($isOn())->toBeTrue();

    Feature::for($brand)->forget('commerce:waiting-room');
    expect($isOn())->toBeFalse();

    Feature::for($brand)->activate('commerce:waiting-room');
    expect($isOn())->toBeTrue();

    Feature::purge('commerce:waiting-room');
    app()->forgetScopedInstances();
    Feature::flushCache();
    expect($isOn())->toBeFalse();
});
