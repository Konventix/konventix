<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Competition\Projections\ProjectEligibleRegistration;
use Konventix\Registration\Events\RegistrationPurged;

/**
 * D-CHK-06: the eligibility row of a purged abandoned checkout is deleted,
 * not merely withdrawn.
 */
it('deletes the eligibility row of a purged registration and keeps the others', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $purged = (string) Str::ulid();
    $kept = (string) Str::ulid();

    $projection = app(ProjectEligibleRegistration::class);
    $projection->submitted($purged, $eventId, $brand->id, (string) Str::ulid());
    $projection->submitted($kept, $eventId, $brand->id, (string) Str::ulid());
    expect(EligibleRegistration::withoutBrandScope()->count())->toBe(2);

    event(new RegistrationPurged($purged, $brand->id, $eventId, now()->toIso8601String()));

    expect(EligibleRegistration::withoutBrandScope()->pluck('registration_id')->all())->toBe([$kept]);
});
