<?php

declare(strict_types=1);

namespace Konventix\GameOps\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A write to a brand's game catalogue, for the audit trail (#686): the token
 * API and the MCP tools opened it to automation, so a save and a retirement
 * leave a `game-ops.*` entry naming who did it. Compliance's wildcard
 * subscriber writes the entry.
 *
 * Actions: `game-ops.game-created`, `game-ops.game-updated` and
 * `game-ops.game-retired`, the subject the game. A null actor records the
 * ambient one: the person, or the API token that acted.
 *
 * Raised through `AfterCommit::dispatch()` only, so a refused or rolled-back
 * write (a dry run) records nothing. Payload is scalars and ULIDs (ADR-0004).
 * Not part of the module's public contract; the catalogue's contract events are
 * `GameCatalogued` and `GameRetired`.
 */
final readonly class GameOpsActionRecorded implements AuditableEvent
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
