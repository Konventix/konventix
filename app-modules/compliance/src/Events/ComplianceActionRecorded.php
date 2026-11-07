<?php

declare(strict_types=1);

namespace Konventix\Compliance\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A write to Compliance's policies or retention rules, for the audit trail
 * (#740): the token API and the MCP tools opened them to automation, and
 * changing how long data is kept or what a legal text says must leave a
 * `compliance.*` entry naming who did it. Compliance's wildcard subscriber
 * writes the entry.
 *
 * Actions: `compliance.policy-created`, `compliance.policy-updated`,
 * `compliance.policy-version-drafted`, `compliance.policy-version-updated`
 * (subject: the row; the context never carries the text), and
 * `compliance.retention-rule-created` / `compliance.retention-rule-updated`
 * (context: category, months, clock, active, scope). A null `brandId` is an
 * operator-wide row. A null `actorUserId` records the ambient actor: the
 * person, or the API token that acted.
 *
 * Raised through `AfterCommit::dispatch()` only, so it never records an act
 * that rolled back, and a dry run discards it. Payload is scalars and ULIDs
 * (ADR-0004). Not part of the module's public contract.
 */
final readonly class ComplianceActionRecorded implements AuditableEvent
{
    /** @param array<string, scalar|null> $context */
    public function __construct(
        public string $action,
        public string $subjectId,
        public ?string $brandId,
        public array $context = [],
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(action: $this->action, subjectId: $this->subjectId, brandId: $this->brandId, actorUserId: null, context: $this->context);
    }
}
