<?php

declare(strict_types=1);

namespace Konventix\Commerce\Reconciliation;

use Carbon\CarbonInterface;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\CheckedInAdmission;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Platform\Reconciliation\DriftSource;

/**
 * Commerce's answers to the read-model reconciliation (#172, ADR-0004): its
 * own orders and its own check-in read model, as scalars. Reads only: plain
 * selects, no transaction, no row lock, keyset-paged.
 *
 * Order status is the whole order lifecycle, so an `abandoned` order is simply
 * not `paid` and appears in neither scan; the status list a lookup returns
 * carries it verbatim for the check to judge.
 */
final class CommerceDriftSource implements DriftSource
{
    private const string SETTLES_REGISTRATION = 'registration';

    private const string SETTLES_CART = 'cart';

    public function provides(): array
    {
        return [
            'commerce.paid-registration-orders',
            'commerce.checked-in-admissions',
            'commerce.order-statuses-by-registration',
            'commerce.checked-in-by-admission',
        ];
    }

    public function scan(string $scan, ?string $after, int $limit, CarbonInterface $settledBefore, ?string $brandId): array
    {
        if ($scan === 'commerce.paid-registration-orders') {
            return $this->paidRegistrationOrders($after, $limit, $settledBefore, $brandId);
        }

        return array_values(CheckedInAdmission::withoutBrandScope()
            ->where('first_checked_in_at', '<=', $settledBefore)
            ->when($brandId !== null, fn ($query) => $query->where('brand_id', $brandId))
            ->when($after !== null, fn ($query) => $query->where('id', '>', $after))
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'brand_id', 'admission_id', 'registration_id'])
            ->map(fn (CheckedInAdmission $row): array => [
                'id' => $row->id,
                'brand_id' => $row->brand_id,
                'admission_id' => $row->admission_id,
                'registration_id' => $row->registration_id,
            ])
            ->all());
    }

    public function lookup(string $lookup, array $keys): array
    {
        if ($lookup === 'commerce.order-statuses-by-registration') {
            return $this->orderStatusesByRegistration($keys);
        }

        $known = [];

        foreach (CheckedInAdmission::withoutBrandScope()->whereIn('admission_id', $keys)->get(['admission_id']) as $row) {
            $known[$row->admission_id] = ['admission_id' => $row->admission_id];
        }

        return $known;
    }

    /**
     * Paid orders that settle a registration, in **both** shapes (#678): a
     * direct order (`settles_type = registration`, `settles_id` is the
     * registration) and a cart order (`settles_type = cart`, the registration
     * sits on its lines as `settles_kind = registration`/`settles_ref`, which
     * is how almost every ordinary purchase looks).
     *
     * **The page is made of orders, the rows of (order, registration) pairs.**
     * A cart order holds several registration lines, so paging by row would
     * cut an order in two at a page boundary and `id > after` would then skip
     * the rest of it. The keyset is therefore the order id, `$limit` counts
     * orders, and a page may carry more rows than that; every order on the page
     * yields at least one row (a cart order without a registration line is
     * filtered out in SQL, not afterwards), so a full page is never mistaken for
     * the last one. A paid order has no line state of its own: lines are only
     * ever undone with the whole order (`OrderLineCancelled` goes out with
     * `OrderCancelled`/`OrderRefunded`), so a `paid` order stands for all of its
     * registration lines.
     *
     * @return list<array<string, scalar|null>>
     */
    private function paidRegistrationOrders(?string $after, int $limit, CarbonInterface $settledBefore, ?string $brandId): array
    {
        $orders = Order::withoutBrandScope()
            ->where('status', OrderStatus::Paid->value)
            ->where('paid_at', '<=', $settledBefore)
            ->where(fn ($query) => $query
                ->where('settles_type', self::SETTLES_REGISTRATION)
                ->orWhere(fn ($cart) => $cart
                    ->where('settles_type', self::SETTLES_CART)
                    ->whereExists(fn ($lines) => $lines
                        ->selectRaw('1')
                        ->from('order_lines')
                        ->whereColumn('order_lines.order_id', 'orders.id')
                        ->where('order_lines.settles_kind', self::SETTLES_REGISTRATION)
                        ->whereNotNull('order_lines.settles_ref'))))
            ->when($brandId !== null, fn ($query) => $query->where('brand_id', $brandId))
            ->when($after !== null, fn ($query) => $query->where('id', '>', $after))
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'brand_id', 'settles_type', 'settles_id']);

        $cartIds = $orders->where('settles_type', self::SETTLES_CART)->pluck('id')->all();
        $refs = [];

        if ($cartIds !== []) {
            $lines = OrderLine::withoutBrandScope()
                ->whereIn('order_id', $cartIds)
                ->where('settles_kind', self::SETTLES_REGISTRATION)
                ->whereNotNull('settles_ref')
                ->orderBy('position')
                ->get(['order_id', 'settles_ref']);

            foreach ($lines as $line) {
                $refs[$line->order_id][(string) $line->settles_ref] = true;
            }
        }

        $rows = [];

        foreach ($orders as $order) {
            $registrationIds = $order->settles_type === self::SETTLES_CART
                ? array_keys($refs[$order->id] ?? [])
                : [$order->settles_id];

            foreach ($registrationIds as $registrationId) {
                $rows[] = [
                    'id' => $order->id,
                    'brand_id' => $order->brand_id,
                    'registration_id' => $registrationId,
                ];
            }
        }

        return $rows;
    }

    /**
     * Every order that touches each of the given registrations, in both
     * shapes (#678), as `{id, status}` pairs (`statuses` stays for callers that
     * only judge the status). The cart half reads `order_lines` by
     * `settles_ref`, bounded by the key batch and served by the
     * `order_lines_settles_ref_index`, joined to its order by primary key.
     * An order with two lines for one registration counts once.
     *
     * @param  list<string>  $keys
     * @return array<string, array<string, mixed>>
     */
    private function orderStatusesByRegistration(array $keys): array
    {
        $orders = [];

        foreach (Order::withoutBrandScope()
            ->where('settles_type', self::SETTLES_REGISTRATION)
            ->whereIn('settles_id', $keys)
            ->get(['id', 'settles_id', 'status']) as $order) {
            $orders[(string) $order->settles_id][$order->id] = $order->status->value;
        }

        $cartLines = OrderLine::withoutBrandScope()
            ->toBase()
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->where('orders.settles_type', self::SETTLES_CART)
            ->where('order_lines.settles_kind', self::SETTLES_REGISTRATION)
            ->whereIn('order_lines.settles_ref', $keys)
            ->get(['order_lines.settles_ref', 'orders.id', 'orders.status']);

        foreach ($cartLines as $line) {
            $orders[(string) $line->settles_ref][(string) $line->id] = (string) $line->status;
        }

        $found = [];

        foreach ($orders as $registrationId => $byOrder) {
            ksort($byOrder);
            $found[$registrationId] = [
                'statuses' => array_values($byOrder),
                'orders' => array_map(
                    static fn (string $id, string $status): array => ['id' => $id, 'status' => $status],
                    array_keys($byOrder),
                    array_values($byOrder),
                ),
            ];
        }

        return $found;
    }
}
