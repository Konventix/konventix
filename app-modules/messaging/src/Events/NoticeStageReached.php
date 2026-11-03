<?php

declare(strict_types=1);

namespace Konventix\Messaging\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * One stage of a notice chain notified its members (#649 AP3; Support's
 * `SupportRequestEscalated`, generalised).
 *
 * Ids only (ADR-0004): the notice, its subject and the people, never the
 * payload or an address. Auditable, because "who was told, when, and who
 * could not be" is what an operator asks a year later. `onCallGap` marks a
 * stage that named the on-call roster and found nobody on call (D-NTF-11).
 */
final class NoticeStageReached implements AuditableEvent
{
    /**
     * @param  list<string>  $notifiedUserIds
     * @param  list<string>  $skippedUserIds
     */
    public function __construct(
        public readonly string $noticeId,
        public readonly string $noticeType,
        public readonly string $operatorId,
        public readonly ?string $brandId,
        public readonly string $subjectType,
        public readonly string $subjectId,
        public readonly int $stagePosition,
        public readonly array $notifiedUserIds,
        public readonly array $skippedUserIds,
        public readonly bool $onCallGap = false,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'messaging.notice.stage-reached',
            subjectId: $this->noticeId,
            brandId: $this->brandId,
            context: [
                'type' => $this->noticeType,
                'subject' => $this->subjectType.':'.$this->subjectId,
                'stage' => $this->stagePosition,
                'notified' => implode(',', $this->notifiedUserIds),
                'skipped' => implode(',', $this->skippedUserIds),
                'on_call_gap' => $this->onCallGap,
            ],
            // The raise and the tick act for nobody: the system did this
            // (ADR-0015 actors).
            actorType: 'system',
            actorId: 'messaging:advance-notices',
        );
    }
}
