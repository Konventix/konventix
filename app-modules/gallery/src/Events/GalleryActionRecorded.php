<?php

declare(strict_types=1);

namespace Konventix\Gallery\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A write to a brand's galleries, for the audit trail (#685): the token API
 * and the MCP tools opened them to automation, and removing images deletes
 * files, so every write leaves a `gallery.*` entry naming who did it.
 * Compliance's wildcard subscriber writes the entry.
 *
 * Actions: `gallery.gallery-created`, `gallery.gallery-updated`,
 * `gallery.gallery-deleted`, `gallery.gallery-published`,
 * `gallery.gallery-unpublished` (subject: the gallery), `gallery.image-updated`
 * (subject: the image), `gallery.images-reordered`, `gallery.images-removed`
 * and `gallery.images-moved` (subject: the gallery the images left; the
 * context carries the count and, for a move, the target). A null
 * `actorUserId` records the ambient actor: the person, or the API token that
 * acted.
 *
 * Raised through `AfterCommit::dispatch()` only, so it never records an act
 * that rolled back, and a dry run discards it. Payload is scalars and ULIDs,
 * never a caption or a file name (ADR-0004). Not part of the module's public
 * contract.
 */
final readonly class GalleryActionRecorded implements AuditableEvent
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
