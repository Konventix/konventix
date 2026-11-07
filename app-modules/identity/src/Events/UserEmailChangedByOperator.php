<?php

declare(strict_types=1);

namespace Konventix\Identity\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * Contract event (SPEC.md): an operator changed an account's address in the
 * console (#529, `Actions\UpdateUserAccount`). Auditable
 * (`identity.email.changed-by-operator`): who, from which address to which,
 * and whether the operator marked the new one verified instead of sending the
 * confirmation link. Fired only when the address actually changes, inside the
 * action's transaction. Scalars only (ADR-0004). Both addresses are kept in
 * clear text by the audit trail (spec decision U10: the issue asks for "old
 * and new address"; the audit log is operator-internal), until the account is
 * erased: Compliance's GDPR handler then nulls them (#701).
 */
final class UserEmailChangedByOperator implements AuditableEvent
{
    public function __construct(
        public readonly string $userId,
        public readonly string $oldEmail,
        public readonly string $newEmail,
        public readonly bool $markedVerified,
        public readonly ?string $actorUserId,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'identity.email.changed-by-operator',
            subjectId: $this->userId,
            actorUserId: $this->actorUserId,
            context: [
                'old_email' => $this->oldEmail,
                'new_email' => $this->newEmail,
                'marked_verified' => $this->markedVerified,
            ],
        );
    }
}
