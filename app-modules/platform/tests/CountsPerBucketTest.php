<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Dashboard\CountsPerBucket;
use Konventix\Platform\Dashboard\DashboardPeriod;
use Konventix\Platform\Data\DashboardCountsCardData;
use Konventix\Platform\Models\Brand;

/**
 * Step 5 (Task 5): rows per bucket in the period's zone — a row at 23:30
 * local time lands on its local day — and the shared card data.
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
});

it('counts rows per local day and leaves rows outside the period out', function (): void {
    $brand = Brand::factory()->create();
    $period = DashboardPeriod::fromRequest(Request::create('/admin?period=30d'), 'Europe/Berlin');

    foreach (['2026-10-15 21:30:00', '2026-10-15 22:30:00', '2026-08-01 12:00:00'] as $at) {
        BrandMembership::factory()->create([
            'user_id' => User::factory()->create()->getKey(),
            'brand_id' => $brand->getKey(),
            'first_seen_at' => CarbonImmutable::parse($at, 'UTC'),
        ]);
    }

    $counts = CountsPerBucket::of(BrandMembership::withoutBrandScope()->where('brand_id', $brand->getKey()), 'first_seen_at', $period);

    // 21:30 UTC is 23:30 in Berlin (the 15th); 22:30 UTC is 00:30 on the 16th.
    expect($counts)->toBe(['2026-10-15' => 1, '2026-10-16' => 1]);
});

it('aligns every brand to the period\'s buckets and totals them', function (): void {
    $period = DashboardPeriod::fromRequest(Request::create('/admin?period=30d'), 'UTC');
    $keys = $period->bucketKeys();

    $data = DashboardCountsCardData::of($period, ['a' => [$keys[0] => 2], 'b' => [$keys[1] => 3]], ['a' => 'Brand A', 'b' => 'Brand B'], ['a' => 10, 'b' => 20]);

    expect($data->total)->toBe(5)
        ->and($data->series[0]->values[0])->toBe(2)
        ->and($data->series[1]->values[1])->toBe(3)
        ->and(count($data->series[0]->values))->toBe(count($keys))
        ->and($data->breakdown[1]->extra)->toBe(20);
});

it('puts a row of Sunday 23:30 local time in that week, not the next, when the period buckets by week', function (): void {
    $brand = Brand::factory()->create();
    $period = DashboardPeriod::fromRequest(Request::create('/admin?period=12m'), 'Europe/Berlin');

    expect($period->bucket)->toBe('week');

    // 21:30 UTC on Sunday 11 Oct is 23:30 in Berlin (CEST): the week of
    // Monday the 5th. 22:30 UTC is 00:30 on Monday the 12th: the next week.
    foreach (['2026-10-11 21:30:00', '2026-10-11 22:30:00'] as $at) {
        BrandMembership::factory()->create([
            'user_id' => User::factory()->create()->getKey(),
            'brand_id' => $brand->getKey(),
            'first_seen_at' => CarbonImmutable::parse($at, 'UTC'),
        ]);
    }

    $counts = CountsPerBucket::of(BrandMembership::withoutBrandScope()->where('brand_id', $brand->getKey()), 'first_seen_at', $period);

    expect($counts)->toBe(['2026-10-05' => 1, '2026-10-12' => 1]);
});

it('leaves a row exactly at the period\'s end out and keeps the last instant before it in', function (): void {
    $brand = Brand::factory()->create();
    $period = DashboardPeriod::fromRequest(Request::create('/admin?period=30d'), 'UTC');

    foreach ([$period->end->utc(), $period->end->utc()->subSecond()] as $at) {
        BrandMembership::factory()->create([
            'user_id' => User::factory()->create()->getKey(),
            'brand_id' => $brand->getKey(),
            'first_seen_at' => $at,
        ]);
    }

    $counts = CountsPerBucket::of(BrandMembership::withoutBrandScope()->where('brand_id', $brand->getKey()), 'first_seen_at', $period);

    expect(array_sum($counts))->toBe(1);
});
