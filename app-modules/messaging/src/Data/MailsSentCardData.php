<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Konventix\Platform\Dashboard\DashboardPeriod;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The "Mails versendet" card's answer (#504): the period's zone and bucket
 * size, the bucket starts (calendar days in that zone), the total, one
 * series and one breakdown line per selected brand (zeros included), and
 * the sending budgets behind those brands.
 */
#[TypeScript]
final class MailsSentCardData extends Data
{
    /**
     * @param  array<int, string>  $buckets
     * @param  array<int, MailsSentSeriesData>  $series
     * @param  array<int, MailsSentBrandData>  $breakdown
     * @param  array<int, MailQuotaBudgetData>  $budgets
     */
    public function __construct(
        public readonly string $timezone,
        public readonly string $bucket,
        /** @var array<int, string> */
        public readonly array $buckets,
        public readonly int $total,
        /** @var array<int, MailsSentSeriesData> */
        #[DataCollectionOf(MailsSentSeriesData::class)]
        public readonly array $series,
        /** @var array<int, MailsSentBrandData> */
        #[DataCollectionOf(MailsSentBrandData::class)]
        public readonly array $breakdown,
        /** @var array<int, MailQuotaBudgetData> */
        #[DataCollectionOf(MailQuotaBudgetData::class)]
        public readonly array $budgets,
    ) {}

    /**
     * @param  array<string, array<string, int>>  $perBrand  brand id => bucket => count (MailsSentPerBucket)
     * @param  array<string, string>  $brandNames
     * @param  list<MailQuotaBudgetData>  $budgets
     */
    public static function of(DashboardPeriod $period, array $perBrand, array $brandNames, array $budgets): self
    {
        $keys = $period->bucketKeys();
        $series = [];
        $breakdown = [];
        $total = 0;

        foreach ($perBrand as $brandId => $counts) {
            $brandId = (string) $brandId;
            $name = $brandNames[$brandId] ?? $brandId;
            $values = array_map(fn (string $key): int => (int) ($counts[$key] ?? 0), $keys);
            $sent = (int) array_sum($values);

            $series[] = new MailsSentSeriesData($brandId, $name, $values);
            $breakdown[] = new MailsSentBrandData($brandId, $name, $sent);
            $total += $sent;
        }

        return new self(
            timezone: $period->timezone,
            bucket: $period->bucket,
            buckets: $keys,
            total: $total,
            series: $series,
            breakdown: $breakdown,
            budgets: $budgets,
        );
    }
}
