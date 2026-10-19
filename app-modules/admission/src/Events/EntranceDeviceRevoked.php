<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An operator revoked a door device from the console (entrance PWA design
 * §4.2): its next request answers 401. `revokedBy` is `console` for an
 * operator, `device` when the tablet revoked itself from its own "Reset
 * device" button, and `system` for any other system actor (no actor user in
 * either case). Raised once per device — a repeat
 * revoke finds the device already revoked and raises nothing.
 *
 * `actorId` names the system actor of a device's own or another
 * system actor's revocation (`admission:entrance-device`, ADR-0015 step 2
 * §5 #13); null keeps the anonymous `system` entry.
 */
final readonly class EntranceDeviceRevoked implements AuditableEvent
{
    public function __construct(
        public string $deviceId,
        public string $checkpointId,
        public string $eventId,
        public string $brandId,
        public ?string $actorUserId,
        public string $label,
        public string $revokedBy = 'console',
        public ?string $actorId = null,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'admission.entrance-device.revoked',
            subjectId: $this->deviceId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            actorType: $this->actorUserId === null ? 'system' : null,
            actorId: $this->actorUserId === null ? $this->actorId : null,
            context: [
                'label' => $this->label,
                'checkpoint_id' => $this->checkpointId,
                'event_id' => $this->eventId,
                'revoked_by' => $this->revokedBy,
            ],
        );
    }
}
