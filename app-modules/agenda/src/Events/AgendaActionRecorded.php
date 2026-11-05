<?php

declare(strict_types=1);

namespace Konventix\Agenda\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;
use Konventix\Platform\Authorization\AfterCommit;

/**
 * Somebody changed the programme (#662): Compliance's wildcard subscriber
 * writes the audit entry, naming whoever acted: a person in the console, the
 * person behind an MCP client, or the API token.
 *
 * Actions: `agenda.tracks-saved`, `agenda.places-saved`,
 * `agenda.competition-selection-saved` (the subject is the event; `count` is
 * the size of the whole set saved), `agenda.item-created`,
 * `agenda.item-updated`, `agenda.item-published`, `agenda.item-cancelled`,
 * `agenda.item-deleted` (the subject is the item).
 *
 * Delivered through `AfterCommit::dispatch()`, so a rolled-back write (a dry
 * run) leaves no entry. Payload is scalars and ULIDs only (ADR-0004); an
 * item's title is already on the public page.
 */
final readonly class AgendaActionRecorded implements AuditableEvent
{
    /** @param array<string, scalar|null> $context */
    public function __construct(
        public string $action,
        public string $subjectId,
        public string $brandId,
        public array $context = [],
    ) {}

    /** @param array<string, scalar|null> $context */
    public static function dispatch(string $action, string $subjectId, string $brandId, array $context = []): void
    {
        AfterCommit::dispatch(new self($action, $subjectId, $brandId, $context));
    }

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(action: $this->action, subjectId: $this->subjectId, brandId: $this->brandId, actorUserId: null, context: $this->context);
    }
}
