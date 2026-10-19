<?php

declare(strict_types=1);

namespace Konventix\Identity\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * The console's OIDC sign-in revoked a role it had granted, because no group
 * of the person maps to it any more (#534, spec §5).
 */
final class ConsoleRoleRevokedByOidc implements AuditableEvent
{
    public function __construct(
        public readonly string $userId,
        public readonly string $roleId,
        public readonly string $roleName,
        public readonly ?string $brandId,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'identity.console-oidc.role-revoked',
            subjectId: $this->userId,
            brandId: $this->brandId,
            context: ['role_id' => $this->roleId, 'role' => $this->roleName],
        );
    }
}
