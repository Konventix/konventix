<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One product variant on the event's picking list (F5d): how many units the
 * paid pickup orders ask for in all, how many of those are packed and how many
 * still have to be (`total = prepared + open`), and how many already left
 * with a guest — for the purchasing and the packing.
 *
 * Units a refund credited back are not asked for any more (`total` is the
 * ordered quantity less the credited one, never below what already left).
 * `prepared` counts every unit of a line that is packed or handed over, so a
 * partly collected line is prepared in full. `depositGross` is the deposit
 * (Pfand, D-COM-26) those units were charged, gross and after credits, null
 * for a variant without one — information for whoever counts the money, not
 * a quantity to pack. Money is a decimal string; rows are per currency.
 */
#[TypeScript]
final class PickingListRowData extends Data
{
    public function __construct(
        public readonly string $variantId,
        public readonly string $label,
        public readonly ?string $sku,
        public readonly int $total,
        public readonly int $prepared,
        public readonly int $open,
        public readonly int $handedOver,
        public readonly ?string $depositGross,
        public readonly string $currency,
    ) {}
}
