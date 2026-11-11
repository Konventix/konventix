<?php

declare(strict_types=1);

namespace Konventix\Identity\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An account that never confirmed its address and holds nothing has reached
 * the age the cleanup rule removes it at (#771, D-BOT-05). Compliance listens
 * and opens the deletion request, so every module's own erasure runs; Identity
 * never deletes the account itself.
 *
 * Auditable: the entry `identity.account.unconfirmed-purged` names the rule
 * and the age, beside the `compliance.deletion.dispatched` entry the request
 * writes. Raised through `AfterCommit::dispatch()` only. Payload is scalars
 * and ULIDs (ADR-0004); no address, no name.
 */
final readonly class UnconfirmedAccountExpired implements AuditableEvent
{
    public function __construct(
        public string $userId,
        public string $rule,
        public int $days,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'identity.account.unconfirmed-purged',
            subjectId: $this->userId,
            context: ['rule' => $this->rule, 'days' => $this->days],
        );
    }
}
