<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An application registered itself through dynamic registration (ADR-0096,
 * review item 6). Nobody is signed in: there is no actor. The name is what the
 * client called itself (untrusted), the host is where it asked to be sent.
 */
final readonly class McpClientRegistered implements AuditableEvent
{
    public function __construct(public string $clientId, public string $clientName, public string $redirectHost) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'extensibility.mcp.client-registered',
            context: ['client_id' => $this->clientId, 'client' => $this->clientName, 'redirect_host' => $this->redirectHost],
        );
    }
}
