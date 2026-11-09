<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A console user sent a ticket's label to a station again (#655). The subject
 * is the admission, never the holder's name. `againstRule` marks a reprint
 * the badge rules would not have given (#759, D-BDG-26): staff may always.
 */
final readonly class LabelReprintRequested implements AuditableEvent
{
    public function __construct(
        public string $admissionId,
        public string $jobId,
        public string $stationId,
        public string $eventId,
        public string $brandId,
        public ?string $actorUserId,
        public string $label,
        public bool $againstRule = false,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'admission.label-station.reprint-requested',
            subjectId: $this->admissionId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            context: [
                'station_id' => $this->stationId,
                'label' => $this->label,
                'job_id' => $this->jobId,
                'event_id' => $this->eventId,
                'against_rule' => $this->againstRule,
            ],
        );
    }
}
