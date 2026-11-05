<?php

declare(strict_types=1);

namespace Konventix\Event\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * The event moved Running → Published: an operator took back a start (#672),
 * typically one made by mistake. The check-ins recorded while it ran stay.
 *
 * A contract event of its own, deliberately not a second `EventPublished`:
 * `EventPublished` has listeners that stamp "first went public" and bump the
 * shop and seat-plan caches (Registration, Resources), which a state going
 * *back* to published has no business repeating. The three read models that
 * keep a copy of the state (Agenda, Competition, Staffing) listen to this one
 * and project `published`.
 *
 * Audit-logged through Compliance's wildcard subscriber: the lifecycle
 * transitions before it write no entry (the gap is reported in #672), but a
 * reversal is the one an operator may later have to explain.
 */
final readonly class EventStartUndone implements AuditableEvent
{
    public function __construct(
        public string $eventId,
        public string $brandId,
        public string $undoneAt,
        public ?string $actorUserId = null,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'event.start-undone',
            subjectId: $this->eventId,
            brandId: $this->brandId,
            actorUserId: $this->actorUserId,
            context: ['undone_at' => $this->undoneAt],
        );
    }
}
