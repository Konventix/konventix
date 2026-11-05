<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An operator changed a door device's PIN lock from the console (#657,
 * D-LCK-06): set a PIN, changed it, removed it, or only changed the idle time.
 * `pin` is `set`, `changed`, `removed` or `unchanged`. Neither the PIN nor its
 * salt or hash is part of the entry, ever.
 */
final readonly class EntranceDeviceLockChanged implements AuditableEvent
{
    public function __construct(
        public string $deviceId,
        public string $checkpointId,
        public string $eventId,
        public string $brandId,
        public string $actorUserId,
        public string $label,
        public string $pin,
        public int $idleMinutes,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'admission.entrance-device.lock-changed',
            subjectId: $this->deviceId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            context: [
                'label' => $this->label,
                'checkpoint_id' => $this->checkpointId,
                'event_id' => $this->eventId,
                'pin' => $this->pin,
                'idle_minutes' => $this->idleMinutes,
            ],
        );
    }
}
