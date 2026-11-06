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
 * `event.started`, `event.concluded`, `event.cancelled` (context: the reason
 * code), `event.archived`. Taking back a start has its own auditable event,
 * `EventStartUndone`.
 *
 * The same recorder names the other writes of the console and the token API
 * (#750), so a token's change is never anonymous: `event.created`,
 * `event.updated`, `event.hub-layout-saved`, `event.venue-assigned` and
 * `event.venue-unassigned` (subject: the event; context: the venue) and
 * `venue.created`, `venue.updated` (subject: the venue).
 *
 * Separate from the lifecycle's contract events on purpose:
 * `EventStateAnnouncer` re-emits those to rebuild read models and on imports,
 * and a replay is not somebody changing a state. Only the Actions raise this
 * one. Delivered through `AfterCommit::dispatch()`, so a rolled-back change
 * leaves no entry.
 */
final readonly class EventStateChangeRecorded implements AuditableEvent
{
    /** @param array<string, scalar|null> $context ULIDs and codes, never content */
    public function __construct(
        public string $action,
        public string $eventId,
        public string $brandId,
        public array $context = [],
    ) {}

    /** @param array<string, scalar|null> $context */
    public static function dispatch(string $action, string $eventId, string $brandId, array $context = []): void
    {
        AfterCommit::dispatch(new self($action, $eventId, $brandId, $context));
    }

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(action: $this->action, subjectId: $this->eventId, brandId: $this->brandId, actorUserId: null, context: $this->context);
    }
}
