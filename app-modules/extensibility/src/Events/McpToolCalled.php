<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A person called a writing MCP tool (ADR-0096, D-MCP-04): recorded with the
 * person as the actor and the OAuth client beside them (the audit recorder adds
 * `via`/`via_id` while the request acts through a client). Fired for every
 * attempt, refused ones included, so "who asked an AI client to do what" is
 * answerable; the Action's own events record the change itself. Reads are not
 * recorded. Names the tool and the outcome code only — never arguments.
 */
final readonly class McpToolCalled implements AuditableEvent
{
    public function __construct(
        public string $userId,
        public string $tool,
        public string $outcome,
        public bool $dryRun,
        public ?string $brandId,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'extensibility.mcp.tool-called',
            subjectId: null,
            brandId: $this->brandId,
            actorUserId: $this->userId,
            context: ['tool' => $this->tool, 'outcome' => $this->outcome, 'dry_run' => $this->dryRun],
        );
    }
}
