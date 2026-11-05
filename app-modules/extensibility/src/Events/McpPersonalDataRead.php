<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A person had an AI client read a list of personal data (ADR-0096, review
 * item 6): the `list_imported_*` tools. Records the person, the client (the
 * audit recorder adds it as `via_id`) and the tool; never the data, the
 * arguments or the number of rows.
 */
final readonly class McpPersonalDataRead implements AuditableEvent
{
    public function __construct(public string $userId, public string $tool, public ?string $brandId) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'extensibility.mcp.personal-data-read',
            brandId: $this->brandId,
            actorUserId: $this->userId,
            context: ['tool' => $this->tool],
        );
    }
}
