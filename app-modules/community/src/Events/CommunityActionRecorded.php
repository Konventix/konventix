<?php

declare(strict_types=1);

namespace Konventix\Community\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A moderation write on a chat room, for the audit trail (#737): the token API
 * opened the desk's verbs to automation, so every one that changes something
 * leaves a `community.*` entry naming who did it. Compliance's wildcard
 * subscriber writes the entry.
 *
 * Actions: `community.room-locked` and `community.room-unlocked` (subject: the
 * room; the context names the room's subject), `community.message-removed`
 * (subject: the line), `community.participant-muted` and
 * `community.participant-unmuted` (subject: the muted person; the context
 * carries the room and, for a mute, the minutes, null for the rest of the
 * event). Blocking and unblocking a profile keep their own events
 * (`ProfileHidden`, `ProfileUnhidden`). A null `actorUserId` records the
 * ambient actor: the person, or the API token that acted.
 *
 * Raised through `AfterCommit::dispatch()` only, so it never records an act
 * that rolled back, and a dry run discards it. Scalars and ULIDs, never a line
 * or a reason (ADR-0004). This is not part of the module's public contract.
 */
final readonly class CommunityActionRecorded implements AuditableEvent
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
