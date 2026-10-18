<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Konventix\Platform\Dashboard\DashboardCache;
use Konventix\Platform\Dashboard\DashboardPeriod;
use Konventix\Platform\Models\Brand;

/**
 * Trends are cached for five minutes, one entry per brand (#503, addendum
 * §7): "All brands" is the per-brand entries put side by side.
 */
it('keeps one entry per brand, card, period and zone for five minutes', function (): void {
    $a = Brand::factory()->create(['slug' => 'cache-a']);
    $b = Brand::factory()->create(['slug' => 'cache-b']);
    $period = fn (string $preset, string $zone): DashboardPeriod => DashboardPeriod::fromRequest(Request::create('/admin', 'GET', ['period' => $preset]), $zone);

    $calls = [];
    $compute = function (string $brandId) use (&$calls): array {
        $calls[] = $brandId;

        return ['call' => count($calls)];
    };

    $first = app(DashboardCache::class)->remember('test', 'card', [$a->getKey(), $b->getKey()], $period('30d', 'UTC'), $compute);
    $again = app(DashboardCache::class)->remember('test', 'card', [$a->getKey()], $period('30d', 'UTC'), $compute);

    expect($first)->toBe([$a->getKey() => ['call' => 1], $b->getKey() => ['call' => 2]])
        ->and($again)->toBe([$a->getKey() => ['call' => 1]])
        ->and($calls)->toHaveCount(2);

    app(DashboardCache::class)->remember('test', 'card', [$a->getKey()], $period('90d', 'UTC'), $compute);
    app(DashboardCache::class)->remember('test', 'card', [$a->getKey()], $period('30d', 'Europe/Berlin'), $compute);
    app(DashboardCache::class)->remember('test', 'other-card', [$a->getKey()], $period('30d', 'UTC'), $compute);

    expect($calls)->toHaveCount(5);

    $this->travel(DashboardCache::TTL_SECONDS + 1)->seconds();
    app()->forgetScopedInstances();

    expect(app(DashboardCache::class)->remember('test', 'card', [$a->getKey()], $period('30d', 'UTC'), $compute))
        ->toBe([$a->getKey() => ['call' => 6]]);
});
