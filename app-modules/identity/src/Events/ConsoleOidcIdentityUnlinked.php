<?php

declare(strict_types=1);

namespace Konventix\Identity\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An operator removed an account's link to the console's identity provider
 * (#534, spec §4) — audited with who did it. Not `SocialIdentityUnlinked`
 * (R7).
 */
final class ConsoleOidcIdentityUnlinked implements AuditableEvent
{
    public function __construct(
        public readonly string $userId,
        public readonly ?string $actorUserId,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'identity.console-oidc.identity-unlinked',
            subjectId: $this->userId,
            actorUserId: $this->actorUserId,
        );
    }
}
