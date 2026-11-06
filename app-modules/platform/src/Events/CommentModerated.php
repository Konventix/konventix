<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A moderator changed a comment's state (hid, restored, approved or removed
 * it). Audited. The moderator is null when an API token did it; the audit entry then names the token.
 */
final class CommentModerated implements AuditableEvent
{
    use Dispatchable;

    public function __construct(
        public readonly string $commentId,
        public readonly string $brandId,
        public readonly string $module,
        public readonly string $subjectType,
        public readonly string $subjectId,
        public readonly string $state,
        public readonly ?string $moderatedByUserId,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'platform.interactions.comment-moderated',
            subjectId: $this->commentId,
            brandId: $this->brandId,
            actorUserId: $this->moderatedByUserId,
            context: ['module' => $this->module, 'subject_type' => $this->subjectType, 'subject_id' => $this->subjectId, 'state' => $this->state],
        );
    }
}
