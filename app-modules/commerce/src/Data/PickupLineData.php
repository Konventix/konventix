<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\FulfillmentStatus;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One goods line of a pickup order as the people at the pickup point and the
 * guest see it (F5c, D-COM-24): what was ordered, how much has gone out, how
 * much a refund took back, and so what is left to hand over.
 *
 * `leftQuantity` is `quantity − creditedQuantity − handedOverQuantity`, never
 * below zero — the same arithmetic `HandOverLines` refuses on, so a screen
 * that offers "hand over N" never offers more than the Action accepts.
 * `status` is the line's `FulfillmentStatus` (`paid`, `prepared`,
 * `handed_over`), null for a line the order's payment gave none (never for a
 * goods line of a paid pickup order). `minimumAge` is the product's
 * youth-protection mark as it stands now (D-COM-33): 16, 18 or null.
 */
#[TypeScript]
final class PickupLineData extends Data
{
    public function __construct(
        public readonly string $orderLineId,
        public readonly string $label,
        public readonly int $quantity,
        public readonly int $handedOverQuantity,
        public readonly int $creditedQuantity,
        public readonly int $leftQuantity,
        public readonly ?FulfillmentStatus $status,
        public readonly ?int $minimumAge,
        /** ISO-8601 instant, null until prepared. */
        public readonly ?string $preparedAt,
        /** ISO-8601 instant of the latest handover of any unit, null until one went out. */
        public readonly ?string $handedOverAt,
    ) {}
}
