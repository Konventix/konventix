<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\FulfillmentStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;

/**
 * The first step of D-COM-24's line status: when a pickup order is paid, its
 * goods lines become `paid` — what the packers prepare and the pickup point
 * hands over (ADR-0087 point 4). Called by `RecordPaymentSuccess` inside the
 * transaction that marks the order paid, so a line is never `paid` on an
 * order that is not.
 *
 * Only goods lines (`settles_kind = product`): a deposit line is money, not
 * goods, and a registration line is never in a pickup order. Only lines
 * still without a status: an order repaid after a reversal (ADR-0057) keeps
 * what was already prepared or handed over.
 */
final class PaidHandoverLines
{
    public function mark(Order $order): int
    {
        if (! $order->fulfillment_type->needsHandover()) {
            return 0;
        }

        return OrderLine::withoutBrandScope()
            ->where('order_id', $order->getKey())
            ->where('settles_kind', CartLineKind::Product->value)
            ->whereNull('fulfillment_status')
            ->update([
                'fulfillment_status' => FulfillmentStatus::Paid->value,
                'updated_at' => now(),
            ]);
    }
}
