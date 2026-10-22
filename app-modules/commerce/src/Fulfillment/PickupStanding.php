<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Konventix\Commerce\Data\PickupLineData;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;

/**
 * Where the goods lines of pickup orders stand (F5c, D-COM-24): per line the
 * ordered, handed-over and credited units and so what is left — one answer
 * for the reminder (is anything still open?), the lookup the pickup point
 * reads, and the order page, so none of them can count differently from
 * `HandOverLines`, which refuses on exactly this arithmetic: credited units,
 * which a refund took back, are not left to hand over.
 *
 * Goods lines only (`settles_kind = product` with a fulfillment status); a
 * deposit line is money, not goods. Escapes the brand scope — queue workers
 * and the admin host resolve no brand — and reads credits per brand, as
 * `CreditNoteLine::creditedQuantitiesFor()` does. Two queries per brand.
 */
final class PickupStanding
{
    public function __construct(private readonly LineAges $ages) {}

    /**
     * @param  list<Order>  $orders
     * @return array<string, list<PickupLineData>> keyed by order id; every given order present, a list without goods lines for one that has none
     */
    public function linesFor(array $orders): array
    {
        $standing = [];
        $brandOf = [];

        foreach ($orders as $order) {
            $standing[(string) $order->getKey()] = [];
            $brandOf[(string) $order->getKey()] = (string) $order->brand_id;
        }

        if ($orders === []) {
            return $standing;
        }

        /** @var list<OrderLine> $lines */
        $lines = OrderLine::withoutBrandScope()
            ->whereIn('order_id', array_keys($standing))
            ->where('settles_kind', CartLineKind::Product->value)
            ->whereNotNull('fulfillment_status')
            ->orderBy('order_id')
            ->orderBy('position')
            ->get()
            ->all();

        $credited = [];

        foreach (array_unique($brandOf) as $brandId) {
            $lineIds = array_values(array_map(
                static fn (OrderLine $line): string => (string) $line->getKey(),
                array_filter($lines, static fn (OrderLine $line): bool => $brandOf[$line->order_id] === $brandId),
            ));

            $credited += CreditNoteLine::creditedQuantitiesFor($brandId, $lineIds);
        }

        $ages = $this->ages->forLines($lines);

        foreach ($lines as $line) {
            $key = (string) $line->getKey();
            $creditedUnits = (int) ($credited[$key] ?? 0);

            $standing[$line->order_id][] = new PickupLineData(
                orderLineId: $key,
                label: $line->label,
                quantity: $line->quantity,
                handedOverQuantity: $line->handed_over_quantity,
                creditedQuantity: $creditedUnits,
                leftQuantity: max(0, $line->quantity - $creditedUnits - $line->handed_over_quantity),
                status: $line->fulfillment_status,
                minimumAge: $ages[$key] ?? null,
                preparedAt: $line->prepared_at?->toIso8601String(),
                handedOverAt: $line->handed_over_at?->toIso8601String(),
            );
        }

        return $standing;
    }

    /**
     * Whether any unit is left to hand over on these lines.
     *
     * @param  list<PickupLineData>  $lines
     */
    public static function isOpen(array $lines): bool
    {
        foreach ($lines as $line) {
            if ($line->leftQuantity > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The highest minimum age among the lines that still have a unit to hand
     * over (D-COM-33): a line already collected asks nobody for an ID any more.
     *
     * @param  list<PickupLineData>  $lines
     */
    public static function highestAge(array $lines): ?int
    {
        $ages = [];

        foreach ($lines as $line) {
            if ($line->leftQuantity > 0 && $line->minimumAge !== null) {
                $ages[] = $line->minimumAge;
            }
        }

        return $ages === [] ? null : max($ages);
    }
}
