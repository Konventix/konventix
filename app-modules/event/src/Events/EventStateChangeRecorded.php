<?php

declare(strict_types=1);

namespace Konventix\Event\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;
use Konventix\Platform\Authorization\AfterCommit;

/**
 * Somebody changed an event's state: Compliance's wildcard subscriber writes
 * the audit entry, naming whoever acted (#672, operator decision 2026-11-05).
 *
 * Actions: `event.announced`, `event.published`, `event.unpublished`,
 * `event.started`, `event.concluded`, `event.cancelled`, `event.archived`.
 * Taking back a start has its own auditable event, `EventStartUndone`.
 *
 * Separate from the lifecycle's contract events on purpose:
 * `EventStateAnnouncer` re-emits those to rebuild read models and on imports,
 * and a replay is not somebody changing a state. Only the Actions raise this
 * one. Delivered through `AfterCommit::dispatch()`, so a rolled-back change
 * leaves no entry.
 */
final readonly class EventStateChangeRecorded implements AuditableEvent
{
    public function __construct(
        public string $action,
        public string $eventId,
        public string $brandId,
    ) {}

    public static function dispatch(string $action, string $eventId, string $brandId): void
    {
        AfterCommit::dispatch(new self($action, $eventId, $brandId));
    }

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(action: $this->action, subjectId: $this->eventId, brandId: $this->brandId, actorUserId: null);
    }
}
