<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Data\PickupConsoleData;
use Konventix\Commerce\Data\PickupCountsData;
use Konventix\Commerce\Data\PickupOrderData;
use Konventix\Commerce\Data\PickupPointStatusData;
use Konventix\Commerce\Enums\PickupListFilter;
use Konventix\Commerce\Enums\PickupProgress;
use Konventix\Commerce\Models\Order;

/**
 * The pickup point's console page for one event (F5d): turns the orders
 * `PickupOrdersQuery` returned — already inside the console's brands, the
 * event and the search — into `PickupConsoleData`: the status filter and its
 * numbers, one page of order views, the open panel.
 *
 * **One reading of "where an order stands".** The progress of every matching
 * order comes from `PickupStanding::linesFor()` and `PickupProgress::of()`,
 * the arithmetic `HandOverLines` itself refuses on (credited units are not
 * left to hand over), never from SQL that would count a second time. The
 * numbers on the filter are over all matching orders; only the page and the
 * open panel build the full `PickupOrderData` (names, ticket hint, lines).
 * An event's pickup orders are a few hundred to a few thousand, which one
 * pass over their ids and lines carries; nothing is filtered on the client.
 *
 * The panel's order is the one the request named — wherever it stands, so a
 * handover that finishes an order does not pull it from under the person's
 * hands — or, with a search and no named order, the only match: typing or
 * scanning a whole code opens the order. Stateless.
 */
final class PickupConsole
{
    /** Orders shown at first and the steps "show more" takes. */
    public const int PAGE = 50;

    /** The most one page ever lists; a search narrows below it. */
    public const int MAX_LIMIT = 500;

    public function __construct(
        private readonly PickupStanding $standing,
        private readonly PickupOrderViews $views,
        private readonly PickupPoints $points,
    ) {}

    /**
     * @param  Builder<Order>  $orders  `PickupOrdersQuery`'s rows, search included
     * @param  list<string>  $brandIds  the console's brands, for the pickup point
     */
    public function page(
        Builder $orders,
        array $brandIds,
        string $eventId,
        PickupListFilter $filter,
        ?string $search,
        int $limit,
        ?string $selectedOrderId,
    ): PickupConsoleData {
        $limit = max(self::PAGE, min($limit, self::MAX_LIMIT));

        /** @var list<Order> $slim */
        $slim = $orders->clone()
            ->orderBy('orders.paid_at')
            ->orderBy('orders.id')
            ->get(['orders.id', 'orders.brand_id'])
            ->all();

        $lines = $this->standing->linesFor($slim);

        /** @var array<string, PickupProgress> $progress */
        $progress = [];

        foreach ($slim as $order) {
            $progress[(string) $order->getKey()] = PickupProgress::of($lines[(string) $order->getKey()]);
        }

        $matching = array_keys(array_filter($progress, static fn (PickupProgress $step): bool => $filter->matches($step)));
        $shown = array_slice($matching, 0, $limit);

        $selectedId = $selectedOrderId ?? ($search !== null && count($progress) === 1 ? array_key_first($progress) : null);

        $views = $this->viewsFor($orders, array_values(array_unique([...$shown, ...($selectedId === null ? [] : [$selectedId])])));

        return new PickupConsoleData(
            eventId: $eventId,
            pickupPoint: PickupPointStatusData::ofResolution($eventId, $this->points->forEventInBrands($brandIds, $eventId)),
            orders: array_values(array_map(static fn (string $id): PickupOrderData => $views[$id], array_filter($shown, static fn (string $id): bool => isset($views[$id])))),
            selected: $selectedId === null ? null : ($views[$selectedId] ?? null),
            counts: PickupCountsData::ofProgresses($progress),
            truncated: count($matching) > $limit,
            status: $filter,
            search: $search,
            limit: $limit,
        );
    }

    /**
     * The order the panel shows, found within the same authorised rows —
     * null where the id is not one of the caller's (another event or brand).
     *
     * @param  Builder<Order>  $orders
     */
    public function order(Builder $orders, string $orderId): ?PickupOrderData
    {
        return $this->viewsFor($orders, [$orderId])[$orderId] ?? null;
    }

    /**
     * @param  Builder<Order>  $orders
     * @param  list<string>  $orderIds
     * @return array<string, PickupOrderData> by order id
     */
    private function viewsFor(Builder $orders, array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $found = $orders->clone()->whereIn('orders.id', $orderIds)->get()->keyBy(static fn (Order $order): string => (string) $order->getKey());

        $views = [];

        foreach ($this->views->forOrders($found->all()) as $view) {
            $views[$view->orderId] = $view;
        }

        return $views;
    }
}
