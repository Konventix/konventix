<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;

/** Who an invoice is addressed to, without the street. */
final class CommerceOrderInvoicePartyData extends Data
{
    public function __construct(
        public readonly string $name,
        public readonly ?string $email,
        public readonly ?string $city,
        public readonly ?string $countryCode,
        public readonly ?string $vatId,
    ) {}
}
