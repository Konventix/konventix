<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data\Imports;

use Illuminate\Support\Collection;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Spatie\LaravelData\Data;

/**
 * One imported order as the token API lists it: the reference it came in under
 * and its payments. Money stays a string, as everywhere in the API.
 */
final class ImportedOrderData extends Data
{
    /**
     * @param  list<ImportedOrderPaymentData>  $payments
     */
    public function __construct(
        public readonly ?string $reference,
        public readonly string $id,
        public readonly ?string $payerUserId,
        public readonly string $status,
        public readonly string $totalGross,
        public readonly ?string $provider,
        public readonly array $payments,
    ) {}

    /**
     * `of*`, never `from*` (.ai/rules/data.md).
     *
     * @param  Collection<int, Payment>  $payments  the order's payments, oldest first
     */
    public static function ofOrder(Order $order, Collection $payments): self
    {
        return new self(
            reference: $order->getAttribute('reference'),
            id: (string) $order->id,
            payerUserId: $order->payer_user_id,
            status: $order->status->value,
            totalGross: (string) $order->total_gross,
            provider: $payments->first()?->provider,
            payments: array_values($payments->map(static fn (Payment $payment): ImportedOrderPaymentData => new ImportedOrderPaymentData(
                provider: $payment->provider,
                status: $payment->status->value,
                amount: (string) $payment->amount,
                transactionId: $payment->provider_transaction_id,
            ))->all()),
        );
    }
}
