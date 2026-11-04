<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A console user asked a label station for a test label (#655).
 */
final readonly class TestLabelRequested implements AuditableEvent
{
    public function __construct(
        public string $stationId,
        public string $jobId,
        public string $eventId,
        public string $brandId,
        public ?string $actorUserId,
        public string $label,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'admission.label-station.test-requested',
            subjectId: $this->stationId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            context: [
                'label' => $this->label,
                'job_id' => $this->jobId,
                'event_id' => $this->eventId,
            ],
        );
    }
}
