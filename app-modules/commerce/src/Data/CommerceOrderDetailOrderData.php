<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The order block of {@see CommerceOrderDetailData}. */
#[TypeScript]
final class CommerceOrderDetailOrderData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
        public readonly string $brand,
        public readonly string $settlesType,
        public readonly string $settlesId,
        public readonly string $status,
        public readonly string $currency,
        public readonly string $totalNet,
        public readonly string $totalTax,
        public readonly string $totalGross,
        public readonly string $taxTreatment,
        public readonly ?string $provider,
        public readonly ?string $providerLabel,
        public readonly ?string $method,
        public readonly ?string $methodLabel,
        /** The booking dialog's default received day (#359), in the brand's calendar. */
        public readonly string $brandToday,
        public readonly ?string $settlementDueOn,
        public readonly ?string $remindedAt,
        public readonly ?string $paidAt,
        public readonly ?string $createdAt,
        /** #190: the sweep's "stock not released" hint, or null. */
        public readonly ?string $stockNote,
        /** #295: where a sale copied in by hand was really settled; null for every order this instance sold. */
        public readonly ?CommerceOrderLegacyData $legacy,
        /** #4: whether §14 Abs. 4 UStG needs a postal billing address on this order. */
        public readonly bool $billingAddressRequired,
        public readonly ?CommerceOrderBillingPartyData $billingParty,
    ) {}
}
