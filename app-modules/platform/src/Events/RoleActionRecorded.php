<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A change to a role or to who holds it, for the audit trail (#734): roles
 * decide what a person or a token may do, so every write leaves a
 * `platform.role-*` entry naming who did it. Compliance's wildcard subscriber
 * writes the entry.
 *
 * Actions: `platform.role-created` and `platform.role-updated` (subject: the
 * role; the context carries the granted capabilities, comma-separated, and
 * for an update the ones added and removed), `platform.role-assigned` and
 * `platform.role-revoked` (subject: the role; the context carries the user
 * id of the person who gained or lost it). `brandId` is the role's team: a
 * brand, or the operator. A null actor records the ambient one: the person,
 * or the API token that acted.
 *
 * Raised through `AfterCommit::dispatch()` only, so it never records an act
 * that rolled back, and a dry run discards it. Payload is scalars and ULIDs
 * (ADR-0004). This is not part of the module's public contract.
 */
final readonly class RoleActionRecorded implements AuditableEvent
{
    /** @param array<string, scalar|null> $context */
    public function __construct(
        public string $action,
        public string $roleId,
        public string $teamId,
        public array $context = [],
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(action: $this->action, subjectId: $this->roleId, brandId: $this->teamId, actorUserId: null, context: $this->context);
    }
}
