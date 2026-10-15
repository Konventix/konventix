<?php

declare(strict_types=1);

namespace Konventix\Support\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * One stage of the escalation notified its members (design 2026-10-15 §5).
 *
 * Ids only (ADR-0004): the request and the people, never the report text or
 * an address. Auditable, because "who was told, when, and who could not be"
 * is what an operator asks a year later when a report went unanswered.
 */
final class SupportRequestEscalated implements AuditableEvent
{
    /**
     * @param  list<string>  $notifiedUserIds
     * @param  list<string>  $skippedUserIds
     */
    public function __construct(
        public readonly string $requestId,
        public readonly ?string $brandId,
        public readonly int $stagePosition,
        public readonly array $notifiedUserIds,
        public readonly array $skippedUserIds,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'support.request.escalated',
            subjectId: $this->requestId,
            brandId: $this->brandId,
            context: [
                'stage' => $this->stagePosition,
                'notified' => implode(',', $this->notifiedUserIds),
                'skipped' => implode(',', $this->skippedUserIds),
            ],
            // The open listener and the tick act for nobody: the system did
            // this (ADR-0015 actors).
            actorType: 'system',
            actorId: 'support escalation',
        );
    }
}
