<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Data\PickingListData;
use Konventix\Commerce\Data\PickingListRowData;
use Konventix\Commerce\Data\PickupPointStatusData;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\FulfillmentStatus;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\ProductVariant;

/**
 * The picking list of an event's pickup point (F5d, the brief's
 * "Kommissionierliste"): the goods the paid pickup orders ask for, added up
 * per product variant — what has to be bought and packed, what is packed, what
 * is still to pack, what already left — plus the deposit (Pfand, D-COM-26)
 * charged for those units.
 *
 * Reads the orders `PickupOrdersQuery` returned, so the brands, the event and
 * the capability are the caller's, and counts the way `HandOverLines` and
 * `PickupStanding` do: credited units (a refund took them back) are not asked
 * for any more, a line that is `prepared` or `handed_over` is packed in full.
 * One goods line is one variant (a cart holds one line per variant); a
 * deposit line is the goods line's partner by `(order, variant)` and counts
 * its gross less what credit notes took back. Rows are per variant and
 * currency — money is never added across currencies. Stateless.
 */
final class PickingListReader
{
    public function __construct(private readonly PickupPoints $points) {}

    /**
     * @param  Builder<Order>  $orders  `PickupOrdersQuery`'s rows for the event
     * @param  list<string>  $brandIds  the console's brands, for the pickup point
     */
    public function page(Builder $orders, array $brandIds, string $eventId): PickingListData
    {
        $orderRows = $orders->clone()->get(['orders.id', 'orders.currency']);

        return new PickingListData(
            eventId: $eventId,
            pickupPoint: PickupPointStatusData::ofResolution($eventId, $this->points->forEventInBrands($brandIds, $eventId)),
            orderCount: $orderRows->count(),
            rows: $this->rows($orderRows->pluck('currency', 'id')->map(strval(...))->all()),
        );
    }

    /**
     * @param  array<string, string>  $currencies  order id => currency
     * @return list<PickingListRowData>
     */
    private function rows(array $currencies): array
    {
        if ($currencies === []) {
            return [];
        }

        $lines = OrderLine::withoutBrandScope()
            ->whereIn('order_id', array_keys($currencies))
            ->whereIn('settles_kind', [CartLineKind::Product->value, OrderLine::KIND_DEPOSIT])
            ->orderBy('order_id')
            ->orderBy('position')
            ->get(['id', 'brand_id', 'order_id', 'label', 'settles_kind', 'settles_ref', 'quantity', 'handed_over_quantity', 'fulfillment_status', 'line_gross']);

        $goods = $lines->filter(static fn (OrderLine $line): bool => $line->settles_kind === CartLineKind::Product->value && $line->fulfillment_status !== null && $line->settles_ref !== null);
        $deposits = $lines->filter(static fn (OrderLine $line): bool => $line->settles_kind === OrderLine::KIND_DEPOSIT && $line->settles_ref !== null);

        $credited = $this->creditedUnits(array_values($goods->all()));
        $depositCredits = $this->creditedDeposits(array_values($deposits->all()));

        /** @var array<string, array{variantId: string, label: string, currency: string, total: int, prepared: int, open: int, handedOver: int, deposit: numeric-string|null}> $sums */
        $sums = [];

        foreach ($goods as $line) {
            $variantId = (string) $line->settles_ref;
            $currency = $currencies[$line->order_id];
            $key = $variantId.'|'.$currency;
            $handedOver = $line->handed_over_quantity;
            $toProvide = max($line->quantity - ($credited[(string) $line->getKey()] ?? 0), $handedOver);
            $packed = $line->fulfillment_status !== FulfillmentStatus::Paid;

            $sums[$key] ??= ['variantId' => $variantId, 'label' => $line->label, 'currency' => $currency, 'total' => 0, 'prepared' => 0, 'open' => 0, 'handedOver' => 0, 'deposit' => null];
            $sums[$key]['total'] += $toProvide;
            $sums[$key]['handedOver'] += $handedOver;
            $sums[$key][$packed ? 'prepared' : 'open'] += $toProvide;
        }

        foreach ($deposits as $line) {
            $key = $line->settles_ref.'|'.$currencies[$line->order_id];

            if (! isset($sums[$key])) {
                continue;
            }

            $sums[$key]['deposit'] = bcadd($sums[$key]['deposit'] ?? '0.00', bcsub($line->line_gross, $depositCredits[(string) $line->getKey()] ?? '0.00', 2), 2);
        }

        $skus = ProductVariant::withoutBrandScope()
            ->whereKey(array_values(array_unique(array_column($sums, 'variantId'))))
            ->pluck('sku', 'id')
            ->all();

        $rows = array_map(static fn (array $sum): PickingListRowData => new PickingListRowData(
            variantId: $sum['variantId'],
            label: $sum['label'],
            sku: ($skus[$sum['variantId']] ?? null) === '' ? null : ($skus[$sum['variantId']] ?? null),
            total: $sum['total'],
            prepared: $sum['prepared'],
            open: $sum['open'],
            handedOver: $sum['handedOver'],
            depositGross: $sum['deposit'],
            currency: $sum['currency'],
        ), array_values($sums));

        usort($rows, static fn (PickingListRowData $a, PickingListRowData $b): int => [$a->label, $a->variantId, $a->currency] <=> [$b->label, $b->variantId, $b->currency]);

        return $rows;
    }

    /**
     * @param  list<OrderLine>  $lines
     * @return array<string, int> order line id => credited units
     */
    private function creditedUnits(array $lines): array
    {
        $credited = [];

        foreach ($this->byBrand($lines) as $brandId => $ids) {
            $credited += CreditNoteLine::creditedQuantitiesFor($brandId, $ids);
        }

        return $credited;
    }

    /**
     * @param  list<OrderLine>  $lines
     * @return array<string, numeric-string> deposit line id => credited gross
     */
    private function creditedDeposits(array $lines): array
    {
        $credited = [];

        foreach ($this->byBrand($lines) as $brandId => $ids) {
            foreach (CreditNoteLine::creditedTotalsFor($brandId, $ids) as $lineId => $totals) {
                $credited[$lineId] = bcadd($totals['net'], $totals['tax'], 2);
            }
        }

        return $credited;
    }

    /**
     * @param  list<OrderLine>  $lines
     * @return array<string, list<string>> brand id => line ids
     */
    private function byBrand(array $lines): array
    {
        $byBrand = [];

        foreach ($lines as $line) {
            $byBrand[$line->brand_id][] = (string) $line->getKey();
        }

        return $byBrand;
    }
}
