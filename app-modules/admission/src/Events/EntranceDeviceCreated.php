<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An operator paired a new door device from the console (entrance PWA design
 * §4.2). Auditable: handing out a credential that lets a tablet write
 * check-ins is a privileged act. Scalars and ULIDs only (ADR-0004); the token
 * is never part of it.
 */
final readonly class EntranceDeviceCreated implements AuditableEvent
{
    public function __construct(
        public string $deviceId,
        public string $checkpointId,
        public string $eventId,
        public string $brandId,
        public string $actorUserId,
        public string $label,
        public string $expiresAt,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'admission.entrance-device.created',
            subjectId: $this->deviceId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            context: [
                'label' => $this->label,
                'checkpoint_id' => $this->checkpointId,
                'event_id' => $this->eventId,
                'expires_at' => $this->expiresAt,
            ],
        );
    }
}
