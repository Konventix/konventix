<?php

declare(strict_types=1);

namespace Konventix\Community\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A moderator lifted the block of a profile (#110). Audited: who and when.
 */
final readonly class ProfileUnhidden implements AuditableEvent
{
    public function __construct(
        public string $userId,
        public string $brandId,
        public ?string $unhiddenByUserId,
        public string $unhiddenAt,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'community.profile.unhidden',
            subjectId: $this->userId,
            brandId: $this->brandId,
            actorUserId: $this->unhiddenByUserId,
        );
    }
}
