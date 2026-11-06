<?php

declare(strict_types=1);

namespace Konventix\Resources\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * The orga moved a seat (#279). Audit only; nothing listens for it to
 * notify the registrant (no mail, decision 2026-09-10).
 */
final readonly class SeatReseatedByOperator implements AuditableEvent
{
    public function __construct(
        public string $brandId,
        public string $eventId,
        public string $registrationId,
        public string $claimId,
        public string $fromRef,
        public string $toRef,
        public ?string $actorUserId,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'resources.seat.reseated',
            subjectId: $this->registrationId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            context: ['event_id' => $this->eventId, 'claim_id' => $this->claimId, 'from_ref' => $this->fromRef, 'to_ref' => $this->toRef],
        );
    }
}
