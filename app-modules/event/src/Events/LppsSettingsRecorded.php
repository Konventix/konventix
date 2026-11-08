<?php

declare(strict_types=1);

namespace Konventix\Event\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;
use Konventix\Platform\Authorization\AfterCommit;

/**
 * Somebody saved a brand's LAN Party Publishing settings (D-PUB-02, #757):
 * Compliance's wildcard subscriber writes the audit entry, naming whoever
 * acted. Action `lpps.settings-saved`, subject: the brand. The context holds
 * the switch and whether each link is set, never the links themselves.
 * Delivered through `AfterCommit::dispatch()`, so a rolled-back save leaves
 * no entry.
 */
final readonly class LppsSettingsRecorded implements AuditableEvent
{
    /** @param array<string, scalar|null> $context */
    public function __construct(
        public string $action,
        public string $brandId,
        public array $context = [],
    ) {}

    /** @param array<string, scalar|null> $context */
    public static function dispatch(string $action, string $brandId, array $context = []): void
    {
        AfterCommit::dispatch(new self($action, $brandId, $context));
    }

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(action: $this->action, subjectId: $this->brandId, brandId: $this->brandId, actorUserId: null, context: $this->context);
    }
}
