<?php

declare(strict_types=1);

namespace Konventix\Community\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A moderator blocked a profile (#110). Audited: who and when. The reason
 * stays on the row and in the report's `ReportResolved` record.
 */
final readonly class ProfileHidden implements AuditableEvent
{
    public function __construct(
        public string $userId,
        public string $brandId,
        public ?string $hiddenByUserId,
        public string $hiddenAt,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'community.profile.hidden',
            subjectId: $this->userId,
            brandId: $this->brandId,
            actorUserId: $this->hiddenByUserId,
        );
    }
}
