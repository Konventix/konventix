<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Commerce\Models\RegistrationEvent;
use Konventix\Registration\Events\RegistrationPurged;

/**
 * D-CHK-06: Commerce drops its registration-to-event link (#359) when
 * Registration purges an abandoned checkout. Orders are not this listener's
 * business (`PurgeAbandonedCheckouts` decides those).
 */
function purgedLinkRow(string $brandId, string $registrationId): RegistrationEvent
{
    $row = new RegistrationEvent(['registration_id' => $registrationId, 'event_id' => (string) Str::ulid()]);
    $row->forceFill(['brand_id' => $brandId])->save();

    return $row;
}

it('drops the event link of a purged registration and keeps the others', function (): void {
    $brand = $this->withBrand();
    $purged = (string) Str::ulid();
    $kept = (string) Str::ulid();
    purgedLinkRow($brand->id, $purged);
    purgedLinkRow($brand->id, $kept);

    event(new RegistrationPurged($purged, $brand->id, (string) Str::ulid(), now()->toIso8601String()));

    expect(RegistrationEvent::withoutBrandScope()->pluck('registration_id')->all())->toBe([$kept]);
});
