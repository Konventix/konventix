<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

final readonly class ApiTokenRolesChanged implements AuditableEvent
{
    /**
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    public function __construct(
        public string $tokenId,
        public string $operatorId,
        public array $before,
        public array $after,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'extensibility.api-token.roles-changed',
            subjectId: $this->tokenId,
            context: ['before' => implode(',', $this->before), 'after' => implode(',', $this->after)],
        );
    }
}
