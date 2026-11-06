<?php

declare(strict_types=1);

namespace Konventix\Identity\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A change to an account's state, for the audit trail (#742): locking and
 * unlocking take a person out of or back into every brand, so each leaves an
 * `identity.account.*` entry naming who did it. Compliance's wildcard
 * subscriber writes the entry; a null actor records the ambient one, the
 * person or the API token that acted.
 *
 * Actions: `identity.account.locked` (the context carries the operator's
 * reason) and `identity.account.unlocked`. Subject: the account.
 *
 * Raised through `AfterCommit::dispatch()` only, so it never records an act
 * that rolled back and a dry run discards it. Payload is scalars and ULIDs
 * (ADR-0004). Not part of the module's public contract.
 */
final readonly class AccountActionRecorded implements AuditableEvent
{
    /** @param array<string, scalar|null> $context */
    public function __construct(
        public string $action,
        public string $userId,
        public array $context = [],
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(action: $this->action, subjectId: $this->userId, actorUserId: null, context: $this->context);
    }
}
