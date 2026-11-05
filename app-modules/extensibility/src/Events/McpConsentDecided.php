<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A person approved or declined an application on the consent screen
 * (ADR-0096, review item 6). Together with `McpTokenIssued` and
 * `McpClientRegistered` this keeps "who connected which application, when"
 * answerable after the token rows have been pruned. The redirect host is kept
 * (punycode form) because the client's name is only what it called itself.
 */
final readonly class McpConsentDecided implements AuditableEvent
{
    public function __construct(
        public string $userId,
        public string $clientId,
        public string $clientName,
        public string $redirectHost,
        public bool $approved,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: $this->approved ? 'extensibility.mcp.consent-approved' : 'extensibility.mcp.consent-denied',
            actorUserId: $this->userId,
            context: ['client_id' => $this->clientId, 'client' => $this->clientName, 'redirect_host' => $this->redirectHost],
        );
    }
}
