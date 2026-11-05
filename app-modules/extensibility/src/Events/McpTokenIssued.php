<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An access token was issued to a client for a person (ADR-0096, review item
 * 6): `authorization_code` when the grant began, `refresh_token` for every
 * renewal. Names the client and the grant type, never a token.
 */
final readonly class McpTokenIssued implements AuditableEvent
{
    public function __construct(public string $userId, public string $clientId, public string $grantType) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'extensibility.mcp.token-issued',
            actorUserId: $this->userId,
            context: ['client_id' => $this->clientId, 'grant' => $this->grantType],
        );
    }
}
