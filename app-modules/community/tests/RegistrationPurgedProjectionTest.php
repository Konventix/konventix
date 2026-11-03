<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Community\Models\CommunityEventParticipation;
use Konventix\Registration\Events\RegistrationPurged;

/**
 * D-CHK-06: the participation row of a purged abandoned checkout goes with
 * it, whichever brand the module is on.
 */
function purgedParticipation(string $brandId, string $registrationId): void
{
    $row = new CommunityEventParticipation(['id' => $registrationId, 'user_id' => (string) Str::ulid(), 'event_id' => (string) Str::ulid(), 'confirmed' => false]);
    $row->forceFill(['brand_id' => $brandId])->save();
}

it('removes the participation row of a purged registration and keeps the others', function (): void {
    $brand = $this->withBrand();
    $purged = (string) Str::ulid();
    $kept = (string) Str::ulid();
    purgedParticipation($brand->id, $purged);
    purgedParticipation($brand->id, $kept);

    event(new RegistrationPurged($purged, $brand->id, (string) Str::ulid(), now()->toIso8601String()));

    expect(CommunityEventParticipation::withoutBrandScope()->pluck('id')->all())->toBe([$kept]);
});
