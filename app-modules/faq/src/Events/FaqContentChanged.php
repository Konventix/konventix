<?php

declare(strict_types=1);

namespace Konventix\Faq\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An editor changed FAQ content. The audit action is `faq.{subject}.{change}`;
 * the actor comes from the dispatcher's ambient actor (`AfterCommit`).
 */
final readonly class FaqContentChanged implements AuditableEvent
{
    /**
     * @param  'category'|'entry'  $subject
     * @param  'created'|'updated'|'deleted'|'published'|'unpublished'|'reordered'  $change
     */
    public function __construct(
        public string $subject,
        public string $change,
        public string $subjectId,
        public string $brandId,
        public string $slug,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: "faq.{$this->subject}.{$this->change}",
            subjectId: $this->subjectId,
            brandId: $this->brandId,
            context: ['slug' => $this->slug],
        );
    }
}
