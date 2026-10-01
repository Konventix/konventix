<?php

declare(strict_types=1);

namespace Konventix\Compliance\Listeners;

use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Events\OperatorApiSwitched;

/**
 * Audits the operator's API switch (ADR-0073 point 5). The recorder is
 * resolved in handle(), never injected (.ai/rules/listeners.md).
 */
final class RecordOperatorApiSwitched
{
    public function handle(OperatorApiSwitched $event): void
    {
        app(AuditRecorder::class)->record(
            action: $event->enabled ? 'platform.api.enabled' : 'platform.api.disabled',
            subjectId: $event->operatorId,
            actorUserId: $event->actorUserId,
        );
    }
}
