<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registrant;
use Konventix\Registration\Models\Registration;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the operator console's registration list. `registrant` is the
 * display name, or the user's id while the registrant read model has not
 * caught up with the account.
 */
#[TypeScript]
final class RegistrationRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $eventId,
        public readonly string $registrant,
        public readonly ?string $registrantEmail,
        public readonly ?string $registrantUsername,
        public readonly ?string $organization,
        public readonly string $status,
        public readonly string $paymentStatus,
        /** ISO 8601 with the offset, as the CSV export: a system instant (ADR-0027) the page shows in the reader's zone. */
        public readonly string $submittedAt,
        public readonly bool $approvable,
        /** D-REG-15: how many units the act buys. */
        public readonly int $quantity,
        /** D-REG-15: confirmed and above one unit; removing the last unit is a cancellation, which `CancelRegistration` owns. */
        public readonly bool $reducible,
    ) {}

    public static function ofRegistration(Registration $registration, ?Registrant $registrant): self
    {
        return new self(
            id: $registration->getKey(),
            eventId: $registration->event_id,
            registrant: $registrant === null ? $registration->registrant_user_id : $registrant->display_name,
            registrantEmail: $registrant?->email,
            registrantUsername: $registrant?->username,
            organization: $registration->organization_name,
            status: $registration->status->value,
            paymentStatus: $registration->payment_status->value,
            submittedAt: $registration->submitted_at->toIso8601String(),
            approvable: $registration->status === RegistrationStatus::Submitted,
            quantity: $registration->quantity,
            reducible: $registration->status === RegistrationStatus::Confirmed
                && $registration->quantity > 1,
        );
    }
}
