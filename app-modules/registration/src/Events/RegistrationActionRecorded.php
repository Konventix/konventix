<?php

declare(strict_types=1);

namespace Konventix\Registration\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A write to a brand's offer (types, quotas) or to a judgement on a
 * declaration, for the audit trail (#738): the token API and the MCP tools
 * opened them to automation, so each leaves a `registration.*` entry naming
 * who did it. Compliance's wildcard subscriber writes the entry. The entry
 * conditions and the approval already carry their own auditable events.
 *
 * Actions: `registration.type-created`, `registration.type-updated`,
 * `registration.type-deleted`, `registration.quota-created`,
 * `registration.quota-updated`, `registration.quota-types-linked` and
 * `registration.entry-condition.decided` (subject: the registration; the
 * context carries the condition key, the state and the bounded reason code,
 * never a sentence about a person). A null actor records the ambient one: the
 * person, or the API token that acted.
 *
 * Raised through `AfterCommit::dispatch()` only, so it never records an act
 * that rolled back, and a dry run discards it. Payload is scalars and ULIDs
 * (ADR-0004). This is not part of the module's public contract.
 */
final readonly class RegistrationActionRecorded implements AuditableEvent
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
