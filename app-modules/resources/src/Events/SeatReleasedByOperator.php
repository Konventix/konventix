<?php

declare(strict_types=1);

namespace Konventix\Resources\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * The orga gave one seat back (#279). Audit only; nothing
 * notifies the registrant (no mail, decision 2026-09-10).
 */
final readonly class SeatReleasedByOperator implements AuditableEvent
{
    public function __construct(
        public string $brandId,
        public string $eventId,
        public string $registrationId,
        public string $claimId,
        public string $ref,
        public ?string $actorUserId,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'resources.seat.released',
            subjectId: $this->registrationId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            context: ['event_id' => $this->eventId, 'claim_id' => $this->claimId, 'ref' => $this->ref],
        );
    }
}
