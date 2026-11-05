<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * The operator ended every grant to every application at once (ADR-0096,
 * review item L3): the lever next to the MCP switch, because switching MCP off
 * and on again does not.
 */
final readonly class McpGrantsRevokedForAll implements AuditableEvent
{
    public function __construct(public ?string $actorUserId, public int $grants) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'extensibility.mcp.all-grants-revoked',
            actorUserId: $this->actorUserId,
            context: ['grants' => $this->grants],
        );
    }
}
