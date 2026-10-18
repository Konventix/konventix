<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

use Konventix\Admission\Http\Middleware\EnsureEntranceDevice;
use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A door device searched attendees by name (entrance PWA design §5.5,
 * ADR-0033 as amended 2026-09-30): the one place a device is shown names, so
 * the trail says which device did it, under which name tag, and how many
 * people it was shown.
 *
 * **Never the query.** Half a name typed at a door is personal data about a
 * person who is not the subject of the entry; the count is what an auditor
 * needs to tell a lookup from a trawl. Payload is ULIDs and scalars only
 * (ADR-0004).
 */
final readonly class EntranceSearchPerformed implements AuditableEvent
{
    public function __construct(
        public string $deviceId,
        public string $checkpointId,
        public string $eventId,
        public string $brandId,
        public ?string $operatorUserId,
        public ?string $operatorLabel,
        public int $resultCount,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'admission.entrance-search',
            subjectId: $this->deviceId,
            brandId: $this->brandId,
            actorUserId: null,
            actorType: 'system',
            actorId: EnsureEntranceDevice::ACTOR,
            context: [
                'device_id' => $this->deviceId,
                'checkpoint_id' => $this->checkpointId,
                'event_id' => $this->eventId,
                'operator_user_id' => $this->operatorUserId,
                'operator_label' => $this->operatorLabel,
                'result_count' => $this->resultCount,
            ],
        );
    }
}
