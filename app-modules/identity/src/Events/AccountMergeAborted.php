<?php

declare(strict_types=1);

namespace Konventix\Identity\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A merge that was rolled back because a concurrent write kept hitting a
 * unique index even on the retry (#432). Audited so an operator who saw the
 * "try again" message and a support colleague reading the trail agree on
 * what happened: nothing moved. Dispatched after the rollback, never inside
 * the transaction it would otherwise be rolled back with.
 */
final class AccountMergeAborted implements AuditableEvent
{
    public function __construct(
        public readonly string $survivingUserId,
        public readonly ?string $mergedUserId,
        public readonly string $performedByUserId,
        public readonly string $reason,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'identity.accounts.merge-aborted',
            subjectId: $this->survivingUserId,
            actorUserId: $this->performedByUserId,
            context: [
                'merged_user_id' => $this->mergedUserId,
                'reason' => $this->reason,
            ],
        );
    }
}
