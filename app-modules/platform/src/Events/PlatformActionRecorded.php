<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * One audit entry for a Platform write that has no event of its own (#741):
 * a brand, its module switches, a page, the menu, the footer, storage
 * settings, the operator's settings, a theme or a font. The group event is the
 * pattern `RoleActionRecorded` set, so an Action adds one line instead of a
 * class; the entry's action is `platform.<noun>-<verb>` and names the same
 * thing in the trail whether the console or a token did it (a null actor
 * records the ambient one).
 *
 * Raised through `AfterCommit::dispatch()` only, so an act that rolled back
 * leaves nothing. The context is scalars and ULIDs (ADR-0004): what changed,
 * never content, and never a secret: storage settings record whether a secret
 * was set, not what it is. Not part of the module's public contract.
 */
final readonly class PlatformActionRecorded implements AuditableEvent
{
    /** @param array<string, scalar|null> $context */
    public function __construct(
        public string $action,
        public string $subjectId,
        public ?string $brandId = null,
        public array $context = [],
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(action: $this->action, subjectId: $this->subjectId, brandId: $this->brandId, actorUserId: null, context: $this->context);
    }
}
