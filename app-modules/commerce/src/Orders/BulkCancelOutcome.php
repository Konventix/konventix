<?php

declare(strict_types=1);

namespace Konventix\Commerce\Orders;

/**
 * What a bulk "cancel unpaid orders" run did, one entry per order it tried
 * (#359): cancelled, or skipped with the reason. The batch never stops at a
 * failure, so the operator reads exactly which orders are left.
 */
final readonly class BulkCancelOutcome
{
    /**
     * @param  list<array{orderId: string, reference: string, cancelled: bool, reason: string|null}>  $items
     */
    public function __construct(public array $items) {}

    public function cancelledCount(): int
    {
        return count(array_filter($this->items, static fn (array $item): bool => $item['cancelled']));
    }

    public function skippedCount(): int
    {
        return count($this->items) - $this->cancelledCount();
    }

    /**
     * @return array{cancelled: int, skipped: int, items: list<array{orderId: string, reference: string, cancelled: bool, reason: string|null}>}
     */
    public function toArray(): array
    {
        return [
            'cancelled' => $this->cancelledCount(),
            'skipped' => $this->skippedCount(),
            'items' => $this->items,
        ];
    }
}
