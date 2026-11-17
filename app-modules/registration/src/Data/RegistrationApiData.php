<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Registration\Models\Registrant;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Spatie\LaravelData\Data;

/**
 * A registration as the token API lists it (#738). Personal data: the
 * registrant's name and email come from this module's own read model
 * (ADR-0004), and the routes that return it declare `personalData`, so the
 * read is audited. `RegistrationDetailApiData` adds the billing block and the
 * entry-condition declarations.
 */
final class RegistrationApiData extends Data
{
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
    ) {}

    public static function ofModel(Registration $registration, ?Registrant $registrant): self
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
        );
    }
}
