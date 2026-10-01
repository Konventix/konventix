<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

final readonly class ApiTokenRevoked implements AuditableEvent
{
    public function __construct(
        public string $tokenId,
        public string $operatorId,
        public string $name,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'extensibility.api-token.revoked',
            subjectId: $this->tokenId,
            context: ['name' => $this->name],
        );
    }
}
