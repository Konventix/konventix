<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A person ended what an application may do for them (ADR-0096). Their grant
 * to that client is revoked at once: tokens, refresh tokens and open codes.
 */
final readonly class McpGrantRevoked implements AuditableEvent
{
    public function __construct(public string $userId, public string $clientId, public string $clientName) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'extensibility.mcp.grant-revoked',
            actorUserId: $this->userId,
            context: ['client_id' => $this->clientId, 'client' => $this->clientName],
        );
    }
}
