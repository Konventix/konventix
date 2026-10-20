<?php

declare(strict_types=1);

namespace Konventix\Identity\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * Contract event (SPEC.md): the undeliverable mark was lifted explicitly
 * (#529) - by an operator or because the suppression behind a bounce mark
 * (`hard_bounce` or `soft_bounce_repeated`, #562) was lifted. A new address ends the state silently instead
 * (`User::booted()`; `UserProfileUpdated` announces that). Scalars only
 * (ADR-0004). Auditable.
 */
final class UserEmailUndeliverableCleared implements AuditableEvent
{
    public function __construct(
        public readonly string $userId,
        public readonly string $previousReasonCode,
        public readonly string $clearedAt,
        public readonly ?string $actorUserId,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'identity.email.undeliverable-cleared',
            subjectId: $this->userId,
            actorUserId: $this->actorUserId,
            context: ['previous_reason_code' => $this->previousReasonCode],
        );
    }
}
