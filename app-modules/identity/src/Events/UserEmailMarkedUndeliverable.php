<?php

declare(strict_types=1);

namespace Konventix\Identity\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * Contract event (SPEC.md): the account's address is now marked undeliverable
 * (#529) - first mark only, marking a marked account emits nothing. Scalars
 * only (ADR-0004). `actorUserId` is the person who marked it from the
 * console, null for the system (the bounce listener); `note` is the
 * operator's free text. Auditable: the trail names who and why.
 */
final class UserEmailMarkedUndeliverable implements AuditableEvent
{
    public function __construct(
        public readonly string $userId,
        public readonly string $reasonCode,
        public readonly string $markedAt,
        public readonly ?string $actorUserId,
        public readonly ?string $note = null,
    ) {}

    public function auditEntry(): AuditEntry
    {
        $context = ['reason_code' => $this->reasonCode];

        if ($this->note !== null && $this->note !== '') {
            $context['note'] = $this->note;
        }

        return new AuditEntry(
            action: 'identity.email.marked-undeliverable',
            subjectId: $this->userId,
            actorUserId: $this->actorUserId,
            context: $context,
        );
    }
}
