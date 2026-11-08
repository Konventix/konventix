<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What a purchase goal is worth to Plausible (#90): an amount and its
 * currency, nothing that says whose.
 */
#[TypeScript]
final class AnalyticsRevenueData extends Data
{
    public function __construct(
        /** A decimal string, as the order stores it. */
        public readonly string $amount,
        /** ISO 4217. */
        public readonly string $currency,
    ) {}
}
