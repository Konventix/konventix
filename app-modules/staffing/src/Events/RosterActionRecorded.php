<?php

declare(strict_types=1);

namespace Konventix\Staffing\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A roster changed hands (#130): someone was placed on, taken off, confirmed
 * for or declined from a shift, or a shift was published or cancelled.
 * Putting a named person on a door rota, or taking them off it, is a
 * privileged act, so the audit trail records who did it; Compliance's
 * wildcard subscriber writes the entry.
 *
 * Actions: `staffing.claimed`, `staffing.requested` (a claim on an approval
 * team), `staffing.assigned`, `staffing.confirmed`, `staffing.declined`,
 * `staffing.released` (context carries `reason`), `staffing.shift-published`,
 * `staffing.shift-cancelled`, and the planning writes the token API opened to
 * automation (#659): `staffing.team-created`, `staffing.team-updated`,
 * `staffing.team-deleted`, `staffing.shift-created`, `staffing.shift-updated`.
 * The actor for a claim or a give-back is the holder. A null `actorUserId`
 * records the ambient actor: the API token that acted, or the system when no
 * one did.
 *
 * Emitted through `DB::afterCommit()` only, so it never records an act that
 * rolled back. Payload is scalars/ULIDs only (ADR-0004).
 */
final readonly class RosterActionRecorded implements AuditableEvent
{
    /** @param array<string, scalar|null> $context */
    public function __construct(
        public string $action,
        public string $subjectId,
        public string $brandId,
        public ?string $actorUserId,
        public array $context = [],
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(action: $this->action, subjectId: $this->subjectId, brandId: $this->brandId, actorUserId: $this->actorUserId, context: $this->context);
    }
}
