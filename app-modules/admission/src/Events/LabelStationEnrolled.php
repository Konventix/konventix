<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An operator enrolled a label station (#655, D-BDG-02). Auditable like the
 * entrance device it mirrors: the token lets a Raspberry Pi pull labels with
 * personal data. Scalars and ULIDs only (ADR-0004); the token is never part
 * of it.
 */
final readonly class LabelStationEnrolled implements AuditableEvent
{
    public function __construct(
        public string $stationId,
        public string $eventId,
        public string $brandId,
        public ?string $actorUserId,
        public string $label,
        public ?string $checkpointId,
        public ?string $laneId,
        public string $expiresAt,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'admission.label-station.enrolled',
            subjectId: $this->stationId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            context: [
                'label' => $this->label,
                'event_id' => $this->eventId,
                'checkpoint_id' => $this->checkpointId,
                'lane_id' => $this->laneId,
                'expires_at' => $this->expiresAt,
            ],
        );
    }
}
