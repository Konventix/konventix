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
        // The subject column holds a ULID. A subject with another kind of key (an OAuth client's UUID,
        // ADR-0096) goes into the context instead of making the audit write — and the refusal — fail.
        $fits = $event->subjectId === null || strlen($event->subjectId) <= 26;

        app(AuditRecorder::class)->record(
            action: 'authorization.denied',
            subjectId: $fits ? $event->subjectId : null,
            brandId: $event->brandId,
            context: ['action' => $event->actionClass, 'capability' => $event->capability] + ($fits ? [] : ['subject' => $event->subjectId]),
            actorType: $event->actorType,
            actorId: $event->actorId,
        );
    }
}
