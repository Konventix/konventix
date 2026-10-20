<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One currency's block on the revenue card (step-5 §6): paid and refunded
 * per bucket (numbers in currency units, for the chart's geometry only),
 * the totals as decimal strings, the per-brand breakdown.
 */
#[TypeScript]
final class RevenueCurrencyData extends Data
{
    /**
     * @param  list<float>  $paid
     * @param  list<float>  $refunded
     * @param  list<RevenueBrandData>  $breakdown
     */
    public function __construct(
        public readonly string $currency,
        public readonly array $paid,
        public readonly array $refunded,
        public readonly string $totalPaid,
        public readonly string $totalRefunded,
        public readonly string $open,
        #[DataCollectionOf(RevenueBrandData::class)]
        public readonly array $breakdown,
    ) {}
}
