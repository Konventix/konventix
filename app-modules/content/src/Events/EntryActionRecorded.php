<?php

declare(strict_types=1);

namespace Konventix\Content\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An entry was written (#663): created, edited, scheduled, published,
 * unpublished or archived. Publishing is public and, for an announcement,
 * may mail a whole audience, so the trail records who did it and what they
 * chose; Compliance's wildcard subscriber writes the entry.
 *
 * Actions: `content.entry-created`, `content.entry-updated`,
 * `content.entry-scheduled`, `content.entry-published`,
 * `content.entry-unpublished`, `content.entry-archived`. A null `actorUserId`
 * records the ambient actor: the API token or the person behind an MCP
 * client, or the system for the scheduled promotion.
 *
 * Context is the entry's type and slug, and for the two publishing actions the
 * operator's decision on mail: `notify` is what the call asked for (and what a
 * scheduled entry keeps until it goes live), `announced` is whether the
 * announcement event really went out (false for news and pages, for a silent
 * publish and for a scheduled entry whose moment is long past). No title or
 * text: that is user content and has no place in an audit line.
 *
 * Dispatched through `AfterCommit`, so it never records an act that rolled
 * back, a dry run included. Scalars only (ADR-0004).
 */
final readonly class EntryActionRecorded implements AuditableEvent
{
    /** @param array<string, scalar|null> $context */
    public function __construct(
        public string $action,
        public string $entryId,
        public string $brandId,
        public ?string $actorUserId,
        public array $context = [],
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(action: $this->action, subjectId: $this->entryId, brandId: $this->brandId, actorUserId: $this->actorUserId, context: $this->context);
    }
}
