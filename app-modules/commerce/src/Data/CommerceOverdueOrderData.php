<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Carbon\Carbon;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Spatie\LaravelData\Data;

/** One order the "cancel overdue bank transfers" run would cancel (#359, #744), with whole days past its due day. */
final class CommerceOverdueOrderData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $reference,
        public readonly ?string $payerUserId,
        public readonly ?string $billingName,
        public readonly string $currency,
        public readonly string $totalGross,
        public readonly ?string $settlementDueOn,
        public readonly int $daysOverdue,
    ) {}

    /** @param  string  $today  the brand's calendar day (Y-m-d) */
    public static function ofOrder(Order $order, string $today): self
    {
        return new self(
            id: (string) $order->getKey(),
            reference: SettlementInstructions::orderReference($order),
            payerUserId: $order->payer_user_id,
            billingName: $order->billing_party?->displayName(),
            currency: $order->currency,
            totalGross: (string) $order->total_gross,
            settlementDueOn: $order->settlement_due_on?->toDateString(),
            daysOverdue: $order->settlement_due_on === null
                ? 0
                : (int) $order->settlement_due_on->copy()->startOfDay()->diffInDays(Carbon::parse($today)),
        );
    }
}
