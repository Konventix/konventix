<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A moderator closed the open reports on a subject. Audited — and the audit
 * row is the lasting record of the decision: a subject removed by
 * moderation takes its reports with it (the module's purge), so who decided,
 * on which report reasons, with which outcome and why lives here.
 */
final class ReportResolved implements AuditableEvent
{
    use Dispatchable;

    /**
     * @param  list<string>  $reportReasons  the reasons the closed reports were filed under
     * @param  list<string>  $resetFields  the field names a reset named — names, never values
     */
    public function __construct(
        public readonly string $brandId,
        public readonly string $module,
        public readonly string $subjectType,
        public readonly string $subjectId,
        public readonly string $state,
        public readonly string $resolution,
        public readonly ?string $resolvedByUserId,
        public readonly int $reportCount,
        public readonly ?string $reason = null,
        public readonly array $reportReasons = [],
        public readonly array $resetFields = [],
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'platform.interactions.report-resolved',
            subjectId: $this->subjectId,
            brandId: $this->brandId,
            actorUserId: $this->resolvedByUserId,
            context: ['module' => $this->module, 'subject_type' => $this->subjectType, 'state' => $this->state, 'resolution' => $this->resolution, 'report_count' => $this->reportCount, 'report_reasons' => implode(',', $this->reportReasons), 'reason' => $this->reason, 'reset_fields' => implode(',', $this->resetFields)],
        );
    }
}
