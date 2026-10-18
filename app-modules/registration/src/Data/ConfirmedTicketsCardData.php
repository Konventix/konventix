<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Platform\Dashboard\DashboardPeriod;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The "Bestätigte Tickets" card's answer (#514): the period's zone and bucket
 * size, the bucket starts (calendar days in that zone), the total, and one
 * series and one breakdown line per selected brand (zeros included).
 */
#[TypeScript]
final class ConfirmedTicketsCardData extends Data
{
    /**
     * @param  array<int, string>  $buckets
     * @param  array<int, ConfirmedTicketsSeriesData>  $series
     * @param  array<int, ConfirmedTicketsBrandData>  $breakdown
     */
    public function __construct(
        public readonly string $timezone,
        public readonly string $bucket,
        /** @var array<int, string> */
        public readonly array $buckets,
        public readonly int $total,
        /** @var array<int, ConfirmedTicketsSeriesData> */
        #[DataCollectionOf(ConfirmedTicketsSeriesData::class)]
        public readonly array $series,
        /** @var array<int, ConfirmedTicketsBrandData> */
        #[DataCollectionOf(ConfirmedTicketsBrandData::class)]
        public readonly array $breakdown,
    ) {}

    /**
     * @param  array<string, array<string, int>>  $perBrand  brand id => bucket => units (ConfirmedTicketsPerBucket)
     * @param  array<string, string>  $brandNames
     */
    public static function of(DashboardPeriod $period, array $perBrand, array $brandNames): self
    {
        $keys = $period->bucketKeys();
        $series = [];
        $breakdown = [];
        $total = 0;

        foreach ($perBrand as $brandId => $units) {
            $brandId = (string) $brandId;
            $name = $brandNames[$brandId] ?? $brandId;
            $values = array_map(fn (string $key): int => (int) ($units[$key] ?? 0), $keys);
            $confirmed = (int) array_sum($values);

            $series[] = new ConfirmedTicketsSeriesData($brandId, $name, $values);
            $breakdown[] = new ConfirmedTicketsBrandData($brandId, $name, $confirmed);
            $total += $confirmed;
        }

        return new self(
            timezone: $period->timezone,
            bucket: $period->bucket,
            buckets: $keys,
            total: $total,
            series: $series,
            breakdown: $breakdown,
        );
    }
}
