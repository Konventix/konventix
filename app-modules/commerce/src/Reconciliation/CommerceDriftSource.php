<?php

declare(strict_types=1);

namespace Konventix\Commerce\Reconciliation;

use Carbon\CarbonInterface;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\CheckedInAdmission;
use Konventix\Commerce\Models\Order;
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
            return array_values(Order::withoutBrandScope()
                ->where('status', OrderStatus::Paid->value)
                ->where('settles_type', self::SETTLES_REGISTRATION)
                ->where('paid_at', '<=', $settledBefore)
                ->when($brandId !== null, fn ($query) => $query->where('brand_id', $brandId))
                ->when($after !== null, fn ($query) => $query->where('id', '>', $after))
                ->orderBy('id')
                ->limit($limit)
                ->get(['id', 'brand_id', 'settles_id'])
                ->map(fn (Order $order): array => [
                    'id' => $order->id,
                    'brand_id' => $order->brand_id,
                    'registration_id' => $order->settles_id,
                ])
                ->all());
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
            $statuses = [];

            $orders = Order::withoutBrandScope()
                ->where('settles_type', self::SETTLES_REGISTRATION)
                ->whereIn('settles_id', $keys)
                ->get(['settles_id', 'status']);

            foreach ($orders as $order) {
                $statuses[$order->settles_id]['statuses'][] = $order->status->value;
            }

            return $statuses;
        }

        $known = [];

        foreach (CheckedInAdmission::withoutBrandScope()->whereIn('admission_id', $keys)->get(['admission_id']) as $row) {
            $known[$row->admission_id] = ['admission_id' => $row->admission_id];
        }

        return $known;
    }
}
