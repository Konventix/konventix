<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Platform\Dashboard\DashboardPeriod;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The revenue card (step-5 §6, R71): one block per currency — paid and
 * refunded per bucket (numbers, for the chart's geometry only), the totals
 * as decimal strings (for `formatMoney`), and the per-brand breakdown.
 * Money is never summed across currencies.
 */
#[TypeScript]
final class RevenueCardData extends Data
{
    /**
     * @param  list<string>  $buckets
     * @param  list<RevenueCurrencyData>  $currencies
     */
    public function __construct(
        public readonly string $timezone,
        public readonly string $bucket,
        public readonly array $buckets,
        #[DataCollectionOf(RevenueCurrencyData::class)]
        public readonly array $currencies,
    ) {}

    /**
     * @param  array<string, array<string, array{paid: array<string, int>, refunded: array<string, int>, open: int}>>  $perBrand  brand id => currency => cents
     * @param  array<string, string>  $brandNames
     */
    public static function of(DashboardPeriod $period, array $perBrand, array $brandNames): self
    {
        $keys = $period->bucketKeys();
        $byCurrency = [];

        foreach ($perBrand as $brandId => $currencies) {
            foreach ($currencies as $currency => $figures) {
                $byCurrency[$currency][(string) $brandId] = $figures;
            }
        }

        ksort($byCurrency);
        $blocks = [];

        foreach ($byCurrency as $currency => $brands) {
            $paid = array_fill(0, count($keys), 0);
            $refunded = array_fill(0, count($keys), 0);
            $open = 0;
            $breakdown = [];

            foreach ($brands as $brandId => $figures) {
                $brandPaid = 0;
                $brandRefunded = 0;

                foreach ($keys as $at => $key) {
                    $paid[$at] += $figures['paid'][$key] ?? 0;
                    $refunded[$at] += $figures['refunded'][$key] ?? 0;
                    $brandPaid += $figures['paid'][$key] ?? 0;
                    $brandRefunded += $figures['refunded'][$key] ?? 0;
                }

                $open += $figures['open'];
                $breakdown[] = new RevenueBrandData((string) $brandId, $brandNames[$brandId] ?? (string) $brandId, self::money($brandPaid), self::money($brandRefunded), self::money($figures['open']));
            }

            $blocks[] = new RevenueCurrencyData(
                currency: (string) $currency,
                paid: array_values(array_map(fn (int $cents): float => $cents / 100, $paid)),
                refunded: array_values(array_map(fn (int $cents): float => $cents / 100, $refunded)),
                totalPaid: self::money(array_sum($paid)),
                totalRefunded: self::money(array_sum($refunded)),
                open: self::money($open),
                breakdown: $breakdown,
            );
        }

        return new self($period->timezone, $period->bucket, $keys, $blocks);
    }

    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
