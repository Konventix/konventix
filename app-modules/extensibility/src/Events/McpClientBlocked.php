<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * The operator blocked an OAuth client (ADR-0096): the client itself and every
 * grant anyone made to it end at once.
 */
final readonly class McpClientBlocked implements AuditableEvent
{
    public function __construct(public string $clientId, public string $clientName, public ?string $actorUserId) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'extensibility.mcp.client-blocked',
            actorUserId: $this->actorUserId,
            context: ['client_id' => $this->clientId, 'client' => $this->clientName],
        );
    }
}
