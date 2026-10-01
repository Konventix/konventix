<?php

declare(strict_types=1);

namespace Konventix\Compliance\Listeners;

use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Events\ActionAuthorizationDenied;

/**
 * Writes the dispatcher's denials to the audit trail (ADR-0015 "Denials").
 * The recorder is resolved in handle(), never injected: listeners are
 * resolved once per worker (.ai/rules/listeners.md).
 */
final class RecordAuthorizationDenied
{
    public function handle(ActionAuthorizationDenied $event): void
    {
        app(AuditRecorder::class)->record(
            action: 'authorization.denied',
            subjectId: $event->subjectId,
            brandId: $event->brandId,
            context: ['action' => $event->actionClass, 'capability' => $event->capability],
            actorType: $event->actorType,
            actorId: $event->actorId,
        );
    }
}
