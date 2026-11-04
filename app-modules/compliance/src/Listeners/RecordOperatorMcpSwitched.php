<?php

declare(strict_types=1);

namespace Konventix\Compliance\Listeners;

use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Events\OperatorMcpSwitched;

/**
 * Audits the operator's MCP switch (D-MCP-06). The recorder is resolved in
 * handle(), never injected (.ai/rules/listeners.md).
 */
final class RecordOperatorMcpSwitched
{
    public function handle(OperatorMcpSwitched $event): void
    {
        app(AuditRecorder::class)->record(
            action: $event->enabled ? 'platform.mcp.enabled' : 'platform.mcp.disabled',
            subjectId: $event->operatorId,
            actorUserId: $event->actorUserId,
        );
    }
}
