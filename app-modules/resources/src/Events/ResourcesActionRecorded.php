<?php

declare(strict_types=1);

namespace Konventix\Resources\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;
use Konventix\Platform\Authorization\AfterCommit;

/**
 * Somebody changed a seat or a plan where no event of its own says so (#739):
 * the token API and the MCP tools opened them to automation, so each leaves a
 * `resources.*` entry naming who did it (a person in the console, the person
 * behind an MCP client, or the API token). Compliance's wildcard subscriber
 * writes the entry.
 *
 * Actions: `resources.group-name-set` (subject: the claim), `resources.plan-unpublished`,
 * `resources.plan-venue-changed`, `resources.plan-saved` (subject: the plan),
 * `resources.place-reserved` and `resources.reservation-released` (subject: the place).
 * The seat moves that already carry their own audit event
 * (`SeatAssignedByOperator`, `SeatReseatedByOperator`, `SeatReleasedByOperator`)
 * do not raise this one as well.
 *
 * Delivered through `AfterCommit::dispatch()`, so a rolled-back write (a dry
 * run) leaves no entry. Payload is scalars and ULIDs only (ADR-0004), never a
 * group name or a document.
 */
final readonly class ResourcesActionRecorded implements AuditableEvent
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
