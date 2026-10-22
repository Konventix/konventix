<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The pickup code of a paid pickup order on the payer's own order page
 * (F5c, D-COM-22, ADR-0087 point 5): the code in text, its QR as the
 * server's SVG (the typed code says the same for everyone who cannot scan,
 * ADR-0055), and where each goods line stands — `paid`, `prepared`,
 * `handed_over` with the units already collected (D-COM-24). Whoever shows
 * the code collects (D-COM-23): the page says so rather than hiding it.
 *
 * Built by `Fulfillment\DescribeFulfillment::pickupFor()` for a `paid` order
 * only; null before the payment (there is no code yet) and after a refund
 * or reversal (there is nothing to collect). `open` is whether any unit is
 * left to hand over, `minimumAge` the highest age mark among those units
 * (D-COM-33), which turns on the "bring photo ID" line.
 */
#[TypeScript]
final class MyPickupData extends Data
{
    /**
     * @param  list<PickupLineData>  $lines
     */
    public function __construct(
        public readonly string $code,
        public readonly string $qrSvg,
        public readonly array $lines,
        public readonly bool $open,
        public readonly ?int $minimumAge,
    ) {}
}
