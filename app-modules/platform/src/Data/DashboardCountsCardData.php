<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Dashboard\DashboardPeriod;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A count-trend dashboard card's figures (step-5 Task 5): rows per bucket per
 * brand, their total, and a per-brand breakdown with one optional extra
 * number (members in all, active members). Shared by Identity, Gallery and
 * Community; built from per-brand bucket counts.
 */
#[TypeScript]
final class DashboardCountsCardData extends Data
{
    /**
     * @param  list<string>  $buckets
     * @param  list<DashboardCountSeriesData>  $series
     * @param  list<DashboardCountBrandData>  $breakdown
     */
    public function __construct(
        public readonly string $timezone,
        public readonly string $bucket,
        public readonly array $buckets,
        public readonly int $total,
        #[DataCollectionOf(DashboardCountSeriesData::class)]
        public readonly array $series,
        #[DataCollectionOf(DashboardCountBrandData::class)]
        public readonly array $breakdown,
    ) {}

    /**
     * @param  array<string, array<string, int>>  $perBrand  brand id => bucket => rows
     * @param  array<string, string>  $brandNames
     * @param  array<string, int>  $extraPerBrand
     */
    public static function of(DashboardPeriod $period, array $perBrand, array $brandNames, array $extraPerBrand = []): self
    {
        $keys = $period->bucketKeys();
        $series = [];
        $breakdown = [];
        $total = 0;

        foreach ($perBrand as $brandId => $counts) {
            $brandId = (string) $brandId;
            $name = $brandNames[$brandId] ?? $brandId;
            $values = array_map(fn (string $key): int => (int) ($counts[$key] ?? 0), $keys);
            $count = (int) array_sum($values);

            $series[] = new DashboardCountSeriesData($brandId, $name, $values);
            $breakdown[] = new DashboardCountBrandData($brandId, $name, $count, array_key_exists($brandId, $extraPerBrand) ? (int) $extraPerBrand[$brandId] : null);
            $total += $count;
        }

        return new self($period->timezone, $period->bucket, $keys, $total, $series, $breakdown);
    }
}
