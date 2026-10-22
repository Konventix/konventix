<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

use Konventix\Admission\Doors\EntranceDeviceActor;
use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A door device at a pickup point looked up a pre-order by its pickup code
 * (ADR-0087 point 6). The answer names the buyer as a hint (D-COM-23), so the
 * trail says which device asked, under which name tag, and whether an order
 * was found — the search's posture (`EntranceSearchPerformed`, ADR-0033 as
 * amended 2026-09-30).
 *
 * **Never the code**: it is the credential whoever shows it collects with,
 * and a trail that kept it would be a list of them. The handover itself is
 * audited by Commerce, per line (`commerce.order-line.handed-over`). Payload
 * is ULIDs and scalars only (ADR-0004).
 */
final readonly class EntrancePickupLookedUp implements AuditableEvent
{
    public function __construct(
        public string $deviceId,
        public string $checkpointId,
        public string $eventId,
        public string $brandId,
        public ?string $operatorUserId,
        public ?string $operatorLabel,
        public bool $found,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'admission.entrance-pickup-lookup',
            subjectId: $this->deviceId,
            brandId: $this->brandId,
            actorUserId: null,
            context: [
                'device_id' => $this->deviceId,
                'checkpoint_id' => $this->checkpointId,
                'event_id' => $this->eventId,
                'operator_user_id' => $this->operatorUserId,
                'operator_label' => $this->operatorLabel,
                'found' => $this->found,
            ],
            actorType: 'system',
            actorId: EntranceDeviceActor::NAME,
        );
    }
}
