<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\TaxTreatment;
use Konventix\Commerce\Models\Order;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The order block of both pay pages (`pay/Show`, `pay/Order`): the totals as
 * snapshotted on the order and its lines in the shape "my orders" renders.
 *
 * `smallBusinessScheme` is the §19 UStG election settlement resolved for this
 * order (#244): under it no VAT is charged at all and the total's label says
 * so. It is read off the order's `tax_treatment` snapshot, never from a zero
 * `total_tax`.
 */
#[TypeScript]
final class PayOrderData extends Data
{
    /**
     * @param  list<MyOrderLineData>  $lines
     */
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly string $currency,
        public readonly bool $smallBusinessScheme,
        public readonly string $totalNet,
        public readonly string $totalTax,
        public readonly string $totalGross,
        public readonly array $lines,
    ) {}

    /**
     * `of*`, never `from*` (.ai/rules/data.md).
     *
     * @param  list<MyOrderLineData>  $lines
     */
    public static function ofOrder(Order $order, array $lines): self
    {
        return new self(
            id: (string) $order->getKey(),
            status: $order->status->value,
            currency: $order->currency,
            smallBusinessScheme: $order->tax_treatment === TaxTreatment::SmallBusiness,
            totalNet: $order->total_net,
            totalTax: $order->total_tax,
            totalGross: $order->total_gross,
            lines: $lines,
        );
    }
}
