<?php

declare(strict_types=1);

namespace Konventix\Identity\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * The console's OIDC sign-in created an account (#534, spec §5). Scalars
 * only (ADR-0004). No `UserRegistered`: that contract names the brand an
 * account was created through, and a console account has none. The actor
 * is the ambient system actor `identity:console-oidc`.
 */
final class UserCreatedByOidc implements AuditableEvent
{
    public function __construct(
        public readonly string $userId,
        public readonly bool $emailVerified,
        public readonly string $createdAt,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'identity.console-oidc.user-created',
            subjectId: $this->userId,
            context: ['email_verified' => $this->emailVerified],
        );
    }
}
