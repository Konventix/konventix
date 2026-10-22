<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\PickupListFilter;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The pickup point's console for one event as the page reads it (F5d,
 * D-COM-23, D-COM-24): the pickup point, the orders matching the status
 * filter and the search (at most `limit` of them, `truncated` when more
 * match), the numbers on the status filter, and the order whose panel is
 * open — the one the request named, or the only match of a search. The order
 * data is `PickupOrderData`, the same shape the lookup and the future
 * `PickupHandover` contract read; the hints in it never gate.
 */
#[TypeScript]
final class PickupConsoleData extends Data
{
    /**
     * @param  list<PickupOrderData>  $orders
     */
    public function __construct(
        public readonly string $eventId,
        public readonly PickupPointStatusData $pickupPoint,
        public readonly array $orders,
        public readonly ?PickupOrderData $selected,
        public readonly PickupCountsData $counts,
        public readonly bool $truncated,
        public readonly PickupListFilter $status,
        public readonly ?string $search,
        public readonly int $limit,
    ) {}
}
