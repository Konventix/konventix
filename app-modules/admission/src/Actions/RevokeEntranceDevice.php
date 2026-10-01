<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Admission\Events\EntranceDeviceRevoked;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;

/**
 * Revokes a door device (entrance PWA design §4.2): `revoked_at` is set and
 * the device's next request answers 401, at which point the tablet wipes
 * itself (§5.1). A timestamp rather than a delete, so the device's check-ins
 * stay attributable. Idempotent: a device already revoked is left alone and
 * raises nothing, so the audit trail holds one entry per revocation.
 *
 * A null actor is the device revoking itself ("Reset device" in the door app):
 * the event then says so (`revokedBy: 'device'`) instead of naming a user.
 */
final class RevokeEntranceDevice
{
    use AnnouncesAfterCommit;

    public function handle(EntranceDevice $device, ?string $actorUserId = null): void
    {
        DB::transaction(function () use ($device, $actorUserId): void {
            $locked = EntranceDevice::withoutBrandScope()
                ->where('brand_id', $device->brand_id)
                ->whereKey($device->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->isRevoked()) {
                return;
            }

            $locked->forceFill(['revoked_at' => now()])->save();

            $eventId = (string) Checkpoint::withoutBrandScope()
                ->where('brand_id', $locked->brand_id)
                ->whereKey($locked->checkpoint_id)
                ->value('event_id');

            $this->announce(new EntranceDeviceRevoked(
                deviceId: $locked->id,
                checkpointId: $locked->checkpoint_id,
                eventId: $eventId,
                brandId: $locked->brand_id,
                actorUserId: $actorUserId,
                revokedBy: $actorUserId === null ? 'device' : 'console',
                label: $locked->label,
            ));
        });
    }
}
