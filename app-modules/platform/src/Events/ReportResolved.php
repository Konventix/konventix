<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A moderator closed the open reports on a subject. Audited.
 */
final class ReportResolved implements AuditableEvent
{
    use Dispatchable;

    public function __construct(
        public readonly string $brandId,
        public readonly string $module,
        public readonly string $subjectType,
        public readonly string $subjectId,
        public readonly string $state,
        public readonly string $resolution,
        public readonly string $resolvedByUserId,
        public readonly int $reportCount,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'platform.interactions.report-resolved',
            subjectId: $this->subjectId,
            brandId: $this->brandId,
            actorUserId: $this->resolvedByUserId,
            context: ['module' => $this->module, 'subject_type' => $this->subjectType, 'state' => $this->state, 'resolution' => $this->resolution, 'report_count' => $this->reportCount],
        );
    }
}
