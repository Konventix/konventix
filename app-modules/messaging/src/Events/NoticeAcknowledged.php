<?php

declare(strict_types=1);

namespace Konventix\Messaging\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * Somebody acknowledged a notice first (D-NTF-04): no further stage fires.
 * Raised once per notice — a later acknowledgement changes nothing and
 * raises nothing. Ids only (ADR-0004).
 */
final class NoticeAcknowledged implements AuditableEvent
{
    public function __construct(
        public readonly string $noticeId,
        public readonly string $noticeType,
        public readonly ?string $brandId,
        public readonly string $subjectType,
        public readonly string $subjectId,
        public readonly string $userId,
        public readonly string $via,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'messaging.notice.acknowledged',
            subjectId: $this->noticeId,
            brandId: $this->brandId,
            actorUserId: $this->userId,
            context: [
                'type' => $this->noticeType,
                'subject' => $this->subjectType.':'.$this->subjectId,
                'via' => $this->via,
            ],
            actorType: 'user',
            actorId: $this->userId,
        );
    }
}
