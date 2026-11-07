<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The billing party an order snapshots (ADR-0048): a person or an organisation, so personal data. */
#[TypeScript]
final class CommerceOrderBillingPartyData extends Data
{
    public function __construct(
        public readonly ?string $organizationName,
        public readonly ?string $recipientName,
        public readonly ?string $email,
        public readonly ?string $addressLine,
        public readonly ?string $postalCode,
        public readonly ?string $city,
        public readonly ?string $countryCode,
        public readonly ?string $vatId,
        public readonly bool $hasPostalAddress,
    ) {}
}
