<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An order paid outside this instance and copied in by hand (#295,
 * ADR-0058) — what its payer is shown in place of an invoice: where it was
 * paid (`source`, the order's `legacy_source`, e.g. `eventula`) and when
 * (`settledAt`, an ISO-8601 instant).
 */
#[TypeScript]
final class MySettledExternallyData extends Data
{
    public function __construct(
        public readonly string $source,
        public readonly string $settledAt,
    ) {}
}
