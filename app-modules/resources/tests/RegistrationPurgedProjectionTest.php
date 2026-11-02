<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Registration\Events\RegistrationPurged;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceRowReminder;

/**
 * D-CHK-06: bookings, claims and row reminders of a purged abandoned
 * checkout are deleted; another registration's stay.
 */
function purgedSeating(string $brandId, string $registrationId): ResourceClaim
{
    $claim = ResourceClaim::factory()->forRegistration($registrationId)->create(['state' => ClaimState::Released]);

    ResourceBooking::factory()->create([
        'registration_id' => $registrationId,
        'holder_id' => $registrationId,
        'claim_id' => $claim->id,
        'state' => BookingState::Cancelled,
    ]);

    $reminder = new ResourceRowReminder(['claim_id' => $claim->id, 'user_id' => (string) Str::ulid(), 'stage' => '7d', 'sent_at' => now()]);
    $reminder->forceFill(['brand_id' => $brandId])->save();

    return $claim;
}

it('deletes the bookings, claims and reminders of a purged registration and keeps the others', function (): void {
    $brand = $this->withBrand();
    $purged = (string) Str::ulid();
    $kept = (string) Str::ulid();
    purgedSeating($brand->id, $purged);
    $keptClaim = purgedSeating($brand->id, $kept);

    event(new RegistrationPurged($purged, $brand->id, (string) Str::ulid(), now()->toIso8601String()));

    expect(ResourceClaim::withoutBrandScope()->pluck('id')->all())->toBe([$keptClaim->id])
        ->and(ResourceBooking::withoutBrandScope()->pluck('registration_id')->all())->toBe([$kept])
        ->and(ResourceRowReminder::withoutBrandScope()->pluck('claim_id')->all())->toBe([$keptClaim->id]);
});
