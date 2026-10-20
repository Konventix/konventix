<?php

declare(strict_types=1);

namespace Konventix\Commerce\Dashboard;

use Carbon\CarbonImmutable;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Queries\OverdueBankTransferOrdersQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Dashboard\AttentionItem;
use Konventix\Platform\Dashboard\AttentionProvider;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * "Vorkasse past due" (step-5 §6, R71): per brand, pending bank-transfer
 * orders whose due day has passed in the brand's zone — for people who may
 * book the payment. One grouped query across the selected brands.
 */
final class OverdueSettlementAttention implements AttentionProvider
{
    public function module(): string
    {
        return 'commerce';
    }

    public function query(): string
    {
        return OverdueBankTransferOrdersQuery::class;
    }

    public function items(Actor $actor, array $brandIds): array
    {
        $rows = app(ActionDispatcher::class)->as($actor)
            ->query(OverdueBankTransferOrdersQuery::class, $brandIds)
            ->reorder()
            ->toBase()
            ->selectRaw('orders.brand_id as brand_id, count(*) as orders, min(orders.created_at) as oldest_at')
            ->groupBy('orders.brand_id')
            ->get();
        $names = app(ConsoleScope::class)->brandNames();
        $items = [];

        foreach ($rows as $row) {
            $brandId = (string) $row->brand_id;

            $items[] = new AttentionItem(
                key: "commerce.overdue.{$brandId}",
                label: __('Vorkasse past due: :brand', ['brand' => $names[$brandId] ?? $brandId]),
                count: (int) $row->orders,
                oldestAt: CarbonImmutable::parse((string) $row->oldest_at, 'UTC'),
                url: route('admin.orders.index', ['view' => 'awaiting-settlement', 'provider' => SettlementAccount::PROVIDER_BANK_TRANSFER, 'brand' => $brandId], absolute: false),
                severity: AttentionItem::SEVERITY_WARNING,
            );
        }

        return $items;
    }
}
