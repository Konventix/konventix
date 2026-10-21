<?php

declare(strict_types=1);

namespace Konventix\Commerce\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A goods line of a pickup order was packed and waits at the pickup point
 * (D-COM-24, ADR-0087 point 4) — `MarkLinePrepared`, dispatched after its
 * commit through `AfterCommit`, so the audit row names the person who
 * dispatched it (D-COM-31). Scalars only (ADR-0004).
 */
final readonly class OrderLinePrepared implements AuditableEvent
{
    public function __construct(
        public string $orderLineId,
        public string $orderId,
        public string $brandId,
        public int $quantity,
        public string $preparedAt,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'commerce.order-line.prepared',
            subjectId: $this->orderId,
            brandId: $this->brandId,
            context: [
                'order_line_id' => $this->orderLineId,
                'quantity' => $this->quantity,
                'prepared_at' => $this->preparedAt,
            ],
        );
    }
}
