<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Registration\Models\Registrant;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Spatie\LaravelData\Data;

/**
 * One registration with its billing block and the declarations it rests on
 * (#738): the console detail page's own list (spec §9.1, D-REG-19), the
 * declared ones first, then the demanded-but-undeclared ones. Personal data;
 * the list's lighter shape is `RegistrationApiData`.
 */
final class RegistrationDetailApiData extends Data
{
    /**
     * @param  list<EntryConditionAssertionData>  $entryConditions
     */
    public function __construct(
        public readonly string $id,
        public readonly string $eventId,
        public readonly string $registrationTypeId,
        public readonly ?string $registrationTypeName,
        public readonly string $registrantUserId,
        public readonly ?string $registrantName,
        public readonly ?string $registrantEmail,
        public readonly ?string $registrantUsername,
        public readonly ?string $organizationName,
        public readonly string $status,
        public readonly string $paymentStatus,
        public readonly int $quantity,
        public readonly string $submittedAt,
        public readonly ?string $approvedAt,
        public readonly ?string $confirmedAt,
        public readonly ?string $cancelledAt,
        public readonly ?string $billingRecipientName,
        public readonly ?string $billingEmail,
        public readonly ?string $billingAddressLine,
        public readonly ?string $billingPostalCode,
        public readonly ?string $billingCity,
        public readonly ?string $billingCountryCode,
        public readonly ?string $billingVatId,
        public readonly array $entryConditions,
    ) {}

    /**
     * @param  list<EntryConditionAssertionData>  $entryConditions
     */
    public static function ofRegistration(Registration $registration, ?Registrant $registrant, array $entryConditions): self
    {
        $type = $registration->getRelation('registrationType');

        return new self(
            id: (string) $registration->getKey(),
            eventId: $registration->event_id,
            registrationTypeId: $registration->registration_type_id,
            registrationTypeName: $type instanceof RegistrationType ? $type->name : null,
            registrantUserId: $registration->registrant_user_id,
            registrantName: $registrant?->display_name,
            registrantEmail: $registrant?->email,
            registrantUsername: $registrant?->username,
            organizationName: $registration->organization_name,
            status: $registration->status->value,
            paymentStatus: $registration->payment_status->value,
            quantity: $registration->quantity,
            submittedAt: $registration->submitted_at->toIso8601String(),
            approvedAt: $registration->approved_at?->toIso8601String(),
            confirmedAt: $registration->confirmed_at?->toIso8601String(),
            cancelledAt: $registration->cancelled_at?->toIso8601String(),
            billingRecipientName: $registration->billing_recipient_name,
            billingEmail: $registration->billing_email,
            billingAddressLine: $registration->billing_address_line,
            billingPostalCode: $registration->billing_postal_code,
            billingCity: $registration->billing_city,
            billingCountryCode: $registration->billing_country_code,
            billingVatId: $registration->billing_vat_id,
            entryConditions: $entryConditions,
        );
    }
}
