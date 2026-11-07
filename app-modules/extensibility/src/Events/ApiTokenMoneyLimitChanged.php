<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/** A person changed what a token may move in money (#743): old and new value, in cents. */
final readonly class ApiTokenMoneyLimitChanged implements AuditableEvent
{
    public function __construct(
        public string $tokenId,
        public string $operatorId,
        public int $beforeCents,
        public int $afterCents,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'extensibility.api-token.money-limit-changed',
            subjectId: $this->tokenId,
            context: ['before_cents' => $this->beforeCents, 'after_cents' => $this->afterCents],
        );
    }
}
