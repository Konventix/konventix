<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Doors\EntranceDeviceActor;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\EntranceDeviceRevoked;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Revokes a door device (entrance PWA design §4.2): `revoked_at` is set and
 * the device's next request answers 401, at which point the tablet wipes
 * itself (§5.1). A timestamp rather than a delete, so the device's check-ins
 * stay attributable. Idempotent: a device already revoked is left alone and
 * raises nothing, so the audit trail holds one entry per revocation.
 *
 * Two kinds of authority, one Action (addendum R8): a console user holding
 * `admission.manage-checkpoints` for the device's brand, or the device itself
 * ("Reset device" in the door app), which the entrance API dispatches as the
 * system actor `admission:entrance-device` (R6). Who revoked follows from the
 * actor: a user is named and the event says `console`; the entrance-device
 * system actor is no user and the event says `device`; any other system actor
 * is named by its own name and the event says `system`. Called without an
 * actor (a test calling `handle()` directly), a null `$actorUserId` is the
 * device, as before.
 */
final class RevokeEntranceDevice implements AuthorizesRows, AuthorizingAction
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageCheckpoints;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(EntranceDevice $device, ?string $actorUserId = null): void
    {
        $actor = app(ActorContext::class)->current();

        // The tablet's own reset is the entrance-device actor (or, with no
        // actor at all and no user id, the anonymous call of old); any other
        // system actor is the system's act, not the device's.
        $revokedBy = match (true) {
            $actor === null => $actorUserId === null ? 'device' : 'console',
            $actor->type === ActorType::System => $actor->id === EntranceDeviceActor::NAME ? 'device' : 'system',
            default => 'console',
        };
        $revokerId = $actor === null ? $actorUserId : ($actor->type === ActorType::User ? $actor->id : null);

        // §5 #13: a system actor's revocation names it in the audit row
        // (`admission:entrance-device`, or the other actor's name); without
        // an actor it stays the anonymous `system` entry of today.
        $systemActorId = $actor?->type === ActorType::System ? $actor->id : null;

        DB::transaction(function () use ($device, $revokedBy, $revokerId, $systemActorId): void {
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
                actorUserId: $revokerId,
                revokedBy: $revokedBy,
                label: $locked->label,
                actorId: $systemActorId,
            ));
        });
    }
}
