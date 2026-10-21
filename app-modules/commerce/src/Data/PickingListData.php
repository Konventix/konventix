<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The picking list of one event's pickup point (F5d) as the page reads it:
 * the quantities per variant, the pickup point's name for the heading and how
 * many paid pickup orders the quantities come from.
 */
#[TypeScript]
final class PickingListData extends Data
{
    /**
     * @param  list<PickingListRowData>  $rows
     */
    public function __construct(
        public readonly string $eventId,
        public readonly PickupPointStatusData $pickupPoint,
        public readonly int $orderCount,
        public readonly array $rows,
    ) {}
}
