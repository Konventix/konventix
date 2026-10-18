<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One brand's confirmed tickets per bucket (#514), aligned on the card's
 * `buckets` (zeros included).
 */
#[TypeScript]
final class ConfirmedTicketsSeriesData extends Data
{
    /**
     * @param  array<int, int>  $values
     */
    public function __construct(
        public readonly string $brandId,
        public readonly string $brandName,
        /** @var array<int, int> */
        public readonly array $values,
    ) {}
}
