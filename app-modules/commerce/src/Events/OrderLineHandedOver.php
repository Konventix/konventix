<?php

declare(strict_types=1);

namespace Konventix\Commerce\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * Units of a goods line of a pickup order changed hands (D-COM-24,
 * ADR-0087 point 4) — one event per line per `HandOverLines` call, dispatched
 * after its commit through `AfterCommit`, so the audit row names the person
 * (D-COM-31: every handover audited, user and time).
 *
 * `quantity` is what this handover gave out, `handedOverQuantity` the line's
 * running total, `lineQuantity` what was ordered; `completed` says the line
 * is now `handed_over` (nothing left to give out, credited units aside).
 * `ageConfirmed` records that the person handing over confirmed the age of
 * the person collecting (D-COM-33) — true only where a line asked for it.
 *
 * **A handover from a device** (ADR-0087 point 6, Platform's `PickupHandover`)
 * names it in `via` (`entrance_device`) and `viaId` (the device), with the
 * name tag of whoever stood at it, the way the door attributes a scan: a
 * person the device named and its module vouched for (`operatorUserId`, crew
 * of the event) is the audit row's actor, as on an undone check-in; without
 * one the actor is the device's system actor (`viaActor`,
 * `admission:entrance-device`) and a free-text tag is context. A console
 * handover leaves all five null and the row names the signed-in person.
 * Scalars only (ADR-0004).
 */
final readonly class OrderLineHandedOver implements AuditableEvent
{
    public function __construct(
        public string $orderLineId,
        public string $orderId,
        public string $brandId,
        public int $quantity,
        public int $handedOverQuantity,
        public int $lineQuantity,
        public bool $completed,
        public bool $ageConfirmed,
        public string $handedOverAt,
        public ?string $via = null,
        public ?string $viaId = null,
        public ?string $viaActor = null,
        public ?string $operatorUserId = null,
        public ?string $operatorLabel = null,
    ) {}

    public function auditEntry(): AuditEntry
    {
        $context = [
            'order_line_id' => $this->orderLineId,
            'quantity' => $this->quantity,
            'handed_over_quantity' => $this->handedOverQuantity,
            'line_quantity' => $this->lineQuantity,
            'completed' => $this->completed,
            'age_confirmed' => $this->ageConfirmed,
            'handed_over_at' => $this->handedOverAt,
        ];

        if ($this->via === null) {
            return new AuditEntry(
                action: 'commerce.order-line.handed-over',
                subjectId: $this->orderId,
                brandId: $this->brandId,
                context: $context,
            );
        }

        return new AuditEntry(
            action: 'commerce.order-line.handed-over',
            subjectId: $this->orderId,
            brandId: $this->brandId,
            actorUserId: $this->operatorUserId,
            context: [
                ...$context,
                'via' => $this->via,
                'via_id' => $this->viaId,
                'operator_user_id' => $this->operatorUserId,
                'operator_label' => $this->operatorLabel,
            ],
            actorType: $this->operatorUserId === null ? 'system' : null,
            actorId: $this->operatorUserId === null ? $this->viaActor : null,
        );
    }
}
