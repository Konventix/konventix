<?php

declare(strict_types=1);

namespace Konventix\Competition\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A competition's planning was written (#666): a discipline created or
 * changed, a competition created, changed, published, taken back or called
 * off, its prizes replaced, a stage added, removed or its plan saved, a pause
 * entered, changed or deleted, signup closed or reopened, a tournament
 * started, an entry made for a person. Calling a tournament off or putting it on the
 * public pages is a privileged act, so the audit trail records who did it;
 * Compliance's wildcard subscriber writes the entry. It is no contract event:
 * nothing but the audit trail listens.
 *
 * Actions: `competition.discipline-created`, `competition.discipline-updated`,
 * `competition.created`, `competition.updated`, `competition.published`,
 * `competition.unpublished`, `competition.cancelled`, `competition.prizes-saved`,
 * `competition.stage-added`, `competition.stage-updated` (console, #681),
 * `competition.stage-removed`,
 * `competition.stage-plan-saved`, `competition.pause-created`,
 * `competition.pause-updated`, `competition.pause-deleted`,
 * `competition.started`, `competition.finished` (#687), `competition.signup-closed`,
 * `competition.signup-reopened`, and the desk's `competition.entry-created`
 * (#680, D-CMP-57: an organizer entered a person; subject the entrant, ids
 * only). The scheduler's close of a lapsed window
 * (`competition:signup-tick`) is audited too, as the system actor.
 * The actor is the ambient one (`AfterCommit` keeps it): the person in the
 * console, the API token, or the person behind an MCP tool.
 *
 * Emitted through `AfterCommit::dispatch()` only, so a refused write or a
 * dry run records nothing. Payload is scalars and ULIDs only (ADR-0004): ids
 * and names, never a roster.
 */
final readonly class CompetitionPlanningRecorded implements AuditableEvent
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
        return new AuditEntry(action: $this->action, subjectId: $this->subjectId, brandId: $this->brandId, context: $this->context);
    }
}
