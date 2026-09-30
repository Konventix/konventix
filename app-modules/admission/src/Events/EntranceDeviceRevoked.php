<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An operator revoked a door device from the console (entrance PWA design
 * §4.2): its next request answers 401. Raised once per device — a repeat
 * revoke finds the device already revoked and raises nothing.
 */
final readonly class EntranceDeviceRevoked implements AuditableEvent
{
    public function __construct(
        public string $deviceId,
        public string $checkpointId,
        public string $eventId,
        public string $brandId,
        public string $actorUserId,
        public string $label,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'admission.entrance-device.revoked',
            subjectId: $this->deviceId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            context: [
                'label' => $this->label,
                'checkpoint_id' => $this->checkpointId,
                'event_id' => $this->eventId,
            ],
        );
    }
}
