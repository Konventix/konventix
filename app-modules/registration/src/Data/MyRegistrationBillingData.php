<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Registration\Models\Registration;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The billing block of a registrant's own page. Only a registration that was
 * asked for an address has one: a free registration was never asked, and an
 * empty "Billing" heading is an invitation to wonder what is missing.
 */
#[TypeScript]
final class MyRegistrationBillingData extends Data
{
    public function __construct(
        public readonly string $recipientName,
        public readonly ?string $email,
        public readonly ?string $addressLine,
        public readonly ?string $postalCode,
        public readonly ?string $city,
        public readonly ?string $countryCode,
        public readonly ?string $vatId,
    ) {}

    public static function ofRegistration(Registration $registration): ?self
    {
        if ($registration->billing_recipient_name === null) {
            return null;
        }

        return new self(
            recipientName: $registration->billing_recipient_name,
            email: $registration->billing_email,
            addressLine: $registration->billing_address_line,
            postalCode: $registration->billing_postal_code,
            city: $registration->billing_city,
            countryCode: $registration->billing_country_code,
            vatId: $registration->billing_vat_id,
        );
    }
}
