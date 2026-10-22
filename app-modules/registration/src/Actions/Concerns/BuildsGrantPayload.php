<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions\Concerns;

use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * The grants payload other modules materialise entitlements from (SPEC.md
 * "Public contract"): each grant's scalars, its quantity multiplied by the
 * registration's here and nowhere else (Task 19). Shared by
 * `RegistrationConfirmed` and `RegistrationAwaitingDeferredSettlement`, so
 * a seat claimed while awaiting payment is the same claim confirmation
 * would create — which is what makes Resources' idempotency hold across
 * the two.
 */
trait BuildsGrantPayload
{
    /**
     * @return list<array{kind: string, role: string, quantity: int, resource_type_id: string|null, resource_type_ids: list<string>|null, seating_mode: string|null, row_seats_min: int|null, row_seats_max: int|null}>
     */
    private function grantPayloadOf(RegistrationType $registrationType, Registration $registration): array
    {
        return array_values($registrationType->grants
            ->toCollection()
            ->map(fn (GrantData $grant): array => [
                ...$grant->toEventPayload(),
                'quantity' => $grant->quantity * $registration->quantity,
            ])
            ->all());
    }
}
