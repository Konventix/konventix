<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An operator revoked a label station (#655): its next request answers 401.
 * Raised once per station; a repeat revoke raises nothing.
 */
final readonly class LabelStationRevoked implements AuditableEvent
{
    public function __construct(
        public string $stationId,
        public string $eventId,
        public string $brandId,
        public ?string $actorUserId,
        public string $label,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'admission.label-station.revoked',
            subjectId: $this->stationId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            context: [
                'label' => $this->label,
                'event_id' => $this->eventId,
            ],
        );
    }
}
