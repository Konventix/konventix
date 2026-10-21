<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Where a goods line of a pickup order stands (D-COM-24, ADR-0087): paid,
 * then prepared (packed and waiting at the pickup point), then handed over.
 * Only the goods lines of an order whose fulfillment type needs a handover
 * carry one — a registration line, a deposit line and every line of a `none`
 * order keep `null`. The order's payment sets `Paid`; `MarkLinePrepared` and
 * `HandOverLines` move it on, never back.
 *
 * A partial handover leaves the line where it was (`Prepared`) with
 * `handed_over_quantity` counting what already left; only the last unit makes
 * it `HandedOver`.
 */
#[TypeScript]
enum FulfillmentStatus: string
{
    case Paid = 'paid';
    case Prepared = 'prepared';
    case HandedOver = 'handed_over';

    public function label(): string
    {
        return match ($this) {
            self::Paid => __('Paid'),
            self::Prepared => __('Prepared'),
            self::HandedOver => __('Handed over'),
        };
    }
}
