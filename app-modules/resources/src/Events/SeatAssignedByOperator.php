<?php

declare(strict_types=1);

namespace Konventix\Resources\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * The orga seated a registration (#279); `refs` are all places it holds afterwards, `previous_refs` those it held before. Audit only; nothing
 * notifies the registrant (no mail, decision 2026-09-10).
 */
final readonly class SeatAssignedByOperator implements AuditableEvent
{
    /**
     * @param  list<string>  $refs
     * @param  list<string>  $previousRefs  places the claim held before the placement
     */
    public function __construct(
        public string $brandId,
        public string $eventId,
        public string $registrationId,
        public string $claimId,
        public array $refs,
        public ?string $actorUserId,
        public array $previousRefs = [],
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'resources.seat.assigned',
            subjectId: $this->registrationId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            context: ['event_id' => $this->eventId, 'claim_id' => $this->claimId, 'previous_refs' => implode(', ', $this->previousRefs), 'refs' => implode(', ', $this->refs)],
        );
    }
}
