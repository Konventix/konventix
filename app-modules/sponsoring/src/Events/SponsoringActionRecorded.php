<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A write to a brand's sponsors, for the audit trail (#664): the token API
 * and the MCP tools opened them to automation, so every one of them leaves a
 * `sponsoring.*` entry naming who did it. Compliance's wildcard subscriber
 * writes the entry.
 *
 * Actions: `sponsoring.sponsor-created`, `sponsoring.sponsor-updated`,
 * `sponsoring.sponsor-deleted`, `sponsoring.event-sponsors-saved` (subject:
 * the event) and `sponsoring.competition-sponsors-saved` (subject: the
 * competition; the context carries the chosen sponsor ids in order, comma-separated). A null
 * `actorUserId` records the ambient actor: the person, or the API token that
 * acted.
 *
 * Raised through `AfterCommit::dispatch()` only, so it never records an act
 * that rolled back, and a dry run discards it. Payload is scalars and ULIDs
 * (ADR-0004). This is not part of the module's public contract.
 */
final readonly class SponsoringActionRecorded implements AuditableEvent
{
    /** @param array<string, scalar|null> $context */
    public function __construct(
        public string $action,
        public string $subjectId,
        public string $brandId,
        public array $context = [],
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(action: $this->action, subjectId: $this->subjectId, brandId: $this->brandId, actorUserId: null, context: $this->context);
    }
}
