<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Spatie\LaravelData\Data;

/**
 * One order in the token API's list (#744). It names who pays (`payerUserId`
 * and the billing name), so the endpoint is a personal-data read; the lines,
 * invoice and payments are the show's {@see CommerceOrderDetailData}.
 */
final class CommerceOrderListData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
        /** What the payer says at the desk: the last eight characters of the id. */
        public readonly string $reference,
        public readonly ?string $eventId,
        public readonly string $settlesType,
        public readonly string $settlesId,
        public readonly string $status,
        public readonly string $currency,
        public readonly string $totalNet,
        public readonly string $totalGross,
        public readonly string $taxTreatment,
        public readonly ?string $payerUserId,
        public readonly ?string $billingName,
        /** The provider that settled the order (its latest succeeded payment); null while nothing has settled. */
        public readonly ?string $provider,
        public readonly ?string $settlementDueOn,
        public readonly ?string $remindedAt,
        public readonly ?string $paidAt,
        public readonly ?string $createdAt,
    ) {}

    public static function ofOrder(Order $order, ?string $provider): self
    {
        return new self(
            id: (string) $order->getKey(),
            brandId: (string) $order->brand_id,
            reference: SettlementInstructions::orderReference($order),
            eventId: $order->event_id,
            settlesType: (string) $order->settles_type,
            settlesId: (string) $order->settles_id,
            status: $order->status->value,
            currency: $order->currency,
            totalNet: (string) $order->total_net,
            totalGross: (string) $order->total_gross,
            taxTreatment: $order->tax_treatment->value,
            payerUserId: $order->payer_user_id,
            billingName: $order->billing_party?->displayName(),
            provider: $provider,
            settlementDueOn: $order->settlement_due_on?->toDateString(),
            remindedAt: $order->settlement_reminded_at?->toIso8601String(),
            paidAt: $order->paid_at?->toIso8601String(),
            createdAt: $order->created_at?->toIso8601String(),
        );
    }
}
