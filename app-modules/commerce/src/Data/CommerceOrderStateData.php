<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\Order;
use Spatie\LaravelData\Data;

/**
 * What an order looks like after a write on it (#744): its state, not its
 * lines or payments. A token that may book a payment need not hold the right
 * to read orders, so the answer to a write carries nothing the write did not
 * already need.
 */
final class CommerceOrderStateData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
        public readonly string $status,
        public readonly string $currency,
        public readonly string $totalGross,
        public readonly ?string $settlementDueOn,
        public readonly ?string $remindedAt,
        public readonly ?string $paidAt,
        /** True while product stock of a cancelled or refunded order waits to be put back or marked handed out (#190). */
        public readonly bool $stockPending,
    ) {}

    public static function ofOrder(Order $order): self
    {
        return new self(
            id: (string) $order->getKey(),
            brandId: (string) $order->brand_id,
            status: $order->status->value,
            currency: $order->currency,
            totalGross: (string) $order->total_gross,
            settlementDueOn: $order->settlement_due_on?->toDateString(),
            remindedAt: $order->settlement_reminded_at?->toIso8601String(),
            paidAt: $order->paid_at?->toIso8601String(),
            stockPending: $order->stock_note !== null,
        );
    }
}
