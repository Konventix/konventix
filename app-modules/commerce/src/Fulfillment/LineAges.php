<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Platform\Models\Scopes\BrandScope;

/**
 * The youth-protection mark (D-COM-33) of the goods on a pickup order's
 * lines, read when asked: the mark is the product's as it stands now — the
 * check at the pickup point is on the person collecting today, by today's
 * rule, exactly as `HandOverLines` applies it. The pickup mails and the order
 * page use it to say "bring a photo ID" before the guest stands at the
 * counter without one.
 *
 * Escapes the brand scope (mails are written by queue workers and the console
 * runs on the admin host) and asks one query for a whole order.
 */
final class LineAges
{
    /**
     * The highest minimum age any goods line of the order asks for, or null
     * when none is restricted.
     */
    public function highestFor(Order $order): ?int
    {
        $ages = $this->forOrder($order);

        return $ages === [] ? null : max($ages);
    }

    /**
     * Minimum age per order line id, restricted lines only.
     *
     * @return array<string, int>
     */
    public function forOrder(Order $order): array
    {
        /** @var list<OrderLine> $lines */
        $lines = OrderLine::withoutBrandScope()
            ->where('order_id', $order->getKey())
            ->get()
            ->all();

        return $this->forLines($lines);
    }

    /**
     * @param  list<OrderLine>  $lines
     * @return array<string, int> order line id => minimum age, restricted lines only
     */
    public function forLines(array $lines): array
    {
        $variantIds = array_values(array_unique(array_filter(array_map(
            static fn (OrderLine $line): ?string => $line->settles_kind === 'product' ? $line->settles_ref : null,
            $lines,
        ))));

        if ($variantIds === []) {
            return [];
        }

        $ageByVariant = ProductVariant::withoutBrandScope()
            ->whereKey($variantIds)
            ->with(['product' => static fn ($products) => $products->withoutGlobalScope(BrandScope::class)])
            ->get()
            ->mapWithKeys(static fn (ProductVariant $variant): array => [(string) $variant->getKey() => $variant->product?->age_restriction->minimumAge()])
            ->filter()
            ->all();

        $ages = [];

        foreach ($lines as $line) {
            $age = $line->settles_ref === null ? null : ($ageByVariant[$line->settles_ref] ?? null);

            if ($age !== null) {
                $ages[(string) $line->getKey()] = $age;
            }
        }

        return $ages;
    }
}
