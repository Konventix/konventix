<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What a payer who pays at the entrance needs (ADR-0071, spec §5.2): the
 * amount, the order reference to give at the desk, and the brand's own
 * optional sentence (`OnSiteDetailsData::$instructions`). Deliberately no
 * ticket and no invoice: neither exists before the payment is booked.
 */
#[TypeScript]
final class OnSiteInstructionsData extends Data
{
    public function __construct(
        public readonly string $amount,
        public readonly string $currency,
        public readonly string $reference,
        public readonly ?string $instructions,
    ) {}
}
