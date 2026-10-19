<?php

declare(strict_types=1);

namespace Konventix\Identity\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * The console's OIDC sign-in granted a role because the person's groups map
 * to it (#534, spec §5). `brandId` is the role's brand, null for an
 * operator role.
 */
final class ConsoleRoleGrantedByOidc implements AuditableEvent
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
            action: 'identity.console-oidc.role-granted',
            subjectId: $this->userId,
            brandId: $this->brandId,
            context: ['role_id' => $this->roleId, 'role' => $this->roleName],
        );
    }
}
