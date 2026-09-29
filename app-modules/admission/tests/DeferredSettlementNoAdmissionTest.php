<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Registration\Events\RegistrationAwaitingDeferredSettlement;
use Konventix\Registration\Events\RegistrationConfirmed;

/**
 * ADR-0071 point 3, ADR-0005: Admission never learns about money. A
 * registration awaiting a transfer or a payment at the entrance has no
 * admission, so the door cannot admit an unpaid person; the admission
 * appears only once `OrderPaid` has confirmed the registration.
 */
it('issues no admission while a registration only awaits a deferred settlement, and issues on confirmation', function (): void {
    $brand = $this->withBrand();
    $registrationId = (string) Str::ulid();
    $grants = [['kind' => 'admission', 'role' => 'visitor', 'quantity' => 2, 'resource_type_id' => null, 'resource_type_ids' => null, 'seating_mode' => null]];

    event(new RegistrationAwaitingDeferredSettlement(
        registrationId: $registrationId,
        brandId: $brand->id,
        eventId: (string) Str::ulid(),
        registrationTypeId: (string) Str::ulid(),
        registrantUserId: (string) Str::ulid(),
        provider: 'on_site',
        grants: $grants,
        awaitingSince: now()->toIso8601String(),
    ));

    expect(Admission::withoutBrandScope()->where('registration_id', $registrationId)->count())->toBe(0);

    event(new RegistrationConfirmed(
        registrationId: $registrationId,
        registrationTypeId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: $brand->id,
        registrantUserId: (string) Str::ulid(),
        confirmedAt: now()->toIso8601String(),
        grants: $grants,
    ));

    expect(Admission::withoutBrandScope()->where('registration_id', $registrationId)->count())->toBe(2);
});
