<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A write to an event's door plan, for the audit trail (#684): the token API
 * and the MCP tools opened checkpoints, lanes and door checks to automation,
 * and the live door picks every one of them up with its next delta, so each
 * leaves an `admission.*` entry naming who did it. Compliance's wildcard
 * subscriber writes the entry.
 *
 * Actions: `admission.checkpoint-saved`, `admission.checkpoint-deleted`,
 * `admission.lane-saved`, `admission.lane-deleted` and
 * `admission.door-checks-saved` (subject: the event). A null `actorUserId`
 * records the ambient actor: the person, or the API token that acted.
 *
 * Raised through `AfterCommit::dispatch()` only, so it never records an act
 * that rolled back, and a dry run discards it. Payload is scalars and ULIDs
 * (ADR-0004). This is not part of the module's public contract.
 */
final readonly class AdmissionActionRecorded implements AuditableEvent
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
