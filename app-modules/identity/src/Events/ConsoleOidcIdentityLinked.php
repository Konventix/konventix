<?php

declare(strict_types=1);

namespace Konventix\Identity\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An existing account was linked to the console's identity provider by its
 * confirmed address (#534, spec §4.2) — a new way into the account, so it
 * is audited. Not `SocialIdentityLinked` (R7): other modules project those,
 * and the console identity is not theirs.
 */
final class ConsoleOidcIdentityLinked implements AuditableEvent
{
    public function __construct(
        public readonly string $userId,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'identity.console-oidc.identity-linked',
            subjectId: $this->userId,
            context: ['matched_by' => 'verified_email'],
        );
    }
}
