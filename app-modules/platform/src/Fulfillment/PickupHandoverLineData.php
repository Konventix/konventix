<?php

declare(strict_types=1);

namespace Konventix\Platform\Fulfillment;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One goods line of a pickup order as a device sees it (ADR-0087 point 6):
 * what was ordered, what already left, what a refund took back and so what is
 * **left** — the arithmetic the owner refuses on, so the device can never
 * offer more than will be accepted. `handedOverQuantity` is also what the
 * device sends back as the state it saw (`PickupHandover::handOver()`'s
 * `$expectedHandedOver`). `prepared` says the packers have the line ready; it
 * is a hint, never a gate. `minimumAge` is 16 or 18 for a restricted product
 * (D-COM-33), null otherwise.
 */
#[TypeScript]
final class PickupHandoverLineData extends Data
{
    public function __construct(
        public readonly string $orderLineId,
        public readonly string $label,
        public readonly int $quantity,
        public readonly int $handedOverQuantity,
        public readonly int $creditedQuantity,
        public readonly int $leftQuantity,
        public readonly bool $prepared,
        public readonly ?int $minimumAge,
    ) {}
}
