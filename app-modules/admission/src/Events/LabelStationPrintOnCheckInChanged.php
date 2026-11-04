<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An operator switched a label station's printing on check-in (#655,
 * D-BDG-12). Raised only when the setting actually changed.
 */
final readonly class LabelStationPrintOnCheckInChanged implements AuditableEvent
{
    public function __construct(
        public string $stationId,
        public string $eventId,
        public string $brandId,
        public ?string $actorUserId,
        public string $label,
        public bool $enabled,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'admission.label-station.print-on-check-in-changed',
            subjectId: $this->stationId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            context: [
                'label' => $this->label,
                'event_id' => $this->eventId,
                'enabled' => $this->enabled,
            ],
        );
    }
}
