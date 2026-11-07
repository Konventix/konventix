<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** An order's invoice as the order page shows it; the PDF is a separate download. */
#[TypeScript]
final class CommerceOrderInvoiceData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $number,
        public readonly string $issuedOn,
        public readonly string $dueOn,
        public readonly string $totalGross,
        public readonly bool $documentReady,
        public readonly CommerceOrderInvoicePartyData $billingParty,
    ) {}
}
