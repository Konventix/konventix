<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Konventix\Platform\Dashboard\DashboardPeriod;

/**
 * The dashboard's one period (#503, spec "Page"): presets, the custom range
 * and its 24-month cap, the fallback, and the buckets in the given zone.
 * The clock stands at 2026-10-17 12:00 UTC (14:00 in Berlin).
 */
function dashboardPeriodOf(array $query, string $timezone = 'Europe/Berlin'): DashboardPeriod
{
    return DashboardPeriod::fromRequest(Request::create('/admin', 'GET', $query), $timezone);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
});

it('reads the last 30 days by default, as whole days in the zone', function (): void {
    $period = dashboardPeriodOf([]);

    expect($period->key())->toBe('30d')
        ->and($period->preset)->toBe('30d')
        ->and($period->bucket)->toBe(DashboardPeriod::BUCKET_DAY)
        ->and($period->timezone)->toBe('Europe/Berlin')
        ->and($period->from)->toBe('2026-09-18')
        ->and($period->to)->toBe('2026-10-17')
        ->and($period->start->utc()->toIso8601String())->toBe('2026-09-17T22:00:00+00:00')
        ->and($period->end->utc()->toIso8601String())->toBe('2026-10-17T22:00:00+00:00')
        ->and($period->bucketKeys())->toHaveCount(30)
        ->and($period->bucketKeys()[0])->toBe('2026-09-18')
        ->and($period->bucketKeys()[29])->toBe('2026-10-17');
});

it('reads 90 days by day and twelve months by week, starting on a Monday', function (): void {
    $ninety = dashboardPeriodOf(['period' => '90d']);

    expect($ninety->key())->toBe('90d')
        ->and($ninety->bucket)->toBe(DashboardPeriod::BUCKET_DAY)
        ->and($ninety->from)->toBe('2026-07-20')
        ->and($ninety->bucketKeys())->toHaveCount(90);

    $year = dashboardPeriodOf(['period' => '12m']);

    expect($year->key())->toBe('12m')
        ->and($year->bucket)->toBe(DashboardPeriod::BUCKET_WEEK)
        ->and($year->from)->toBe('2025-10-18')
        ->and($year->bucketKeys())->toHaveCount(53)
        ->and($year->bucketKeys()[0])->toBe('2025-10-13')
        ->and($year->bucketKeys()[52])->toBe('2026-10-12');
});

it('reads a custom range by day up to 90 days and by week beyond', function (): void {
    $short = dashboardPeriodOf(['period' => 'custom', 'from' => '2026-08-01', 'to' => '2026-10-17']);

    expect($short->key())->toBe('custom:2026-08-01:2026-10-17')
        ->and($short->preset)->toBe('custom')
        ->and($short->bucket)->toBe(DashboardPeriod::BUCKET_DAY)
        ->and($short->bucketKeys())->toHaveCount(78);

    $long = dashboardPeriodOf(['period' => 'custom', 'from' => '2026-01-01', 'to' => '2026-10-17']);

    expect($long->bucket)->toBe(DashboardPeriod::BUCKET_WEEK)
        ->and($long->bucketKeys()[0])->toBe('2025-12-29');
});

it('clamps a custom end in the future to today', function (): void {
    expect(dashboardPeriodOf(['period' => 'custom', 'from' => '2026-08-01', 'to' => '2026-12-31'])->key())
        ->toBe('custom:2026-08-01:2026-10-17');
});

it('allows a custom range of exactly 24 months and caps a longer one by moving its start', function (): void {
    expect(dashboardPeriodOf(['period' => 'custom', 'from' => '2024-10-17', 'to' => '2026-10-17'])->key())
        ->toBe('custom:2024-10-17:2026-10-17')
        ->and(dashboardPeriodOf(['period' => 'custom', 'from' => '2024-10-16', 'to' => '2026-10-17'])->key())
        ->toBe('custom:2024-10-17:2026-10-17')
        ->and(dashboardPeriodOf(['period' => 'custom', 'from' => '2000-01-01', 'to' => '2026-10-17'])->key())
        ->toBe('custom:2024-10-17:2026-10-17');
});

it('falls back to 30 days for anything it cannot read', function (array $query): void {
    expect(dashboardPeriodOf($query)->key())->toBe('30d');
})->with([
    'unknown preset' => [['period' => '7d']],
    'reversed range' => [['period' => 'custom', 'from' => '2026-10-01', 'to' => '2026-09-01']],
    'impossible day' => [['period' => 'custom', 'from' => '2026-02-30', 'to' => '2026-03-10']],
    'not a date' => [['period' => 'custom', 'from' => 'yesterday', 'to' => '2026-10-17']],
    'missing end' => [['period' => 'custom', 'from' => '2026-10-01']],
]);

it('cuts days at the zone\'s own midnight', function (): void {
    $utc = dashboardPeriodOf([], 'UTC');

    expect($utc->start->toIso8601String())->toBe('2026-09-18T00:00:00+00:00')
        ->and($utc->buckets()[0]->toIso8601String())->toBe('2026-09-18T00:00:00+00:00')
        ->and(dashboardPeriodOf([])->buckets()[0]->toIso8601String())->toBe('2026-09-18T00:00:00+02:00');
});
