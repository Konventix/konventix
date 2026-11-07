<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

final readonly class ApiTokenIssued implements AuditableEvent
{
    /**
     * @param  list<string>  $roleIds
     */
    public function __construct(
        public string $tokenId,
        public string $operatorId,
        public string $name,
        public array $roleIds,
        public ?string $expiresAt,
        public int $moneyLimitCents = 0,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'extensibility.api-token.issued',
            subjectId: $this->tokenId,
            context: ['name' => $this->name, 'roles' => implode(',', $this->roleIds), 'expires_at' => $this->expiresAt, 'money_limit_cents' => $this->moneyLimitCents],
        );
    }
}
