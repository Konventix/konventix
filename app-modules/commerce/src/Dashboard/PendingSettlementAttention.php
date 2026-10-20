<?php

declare(strict_types=1);

namespace Konventix\Commerce\Dashboard;

use Carbon\CarbonImmutable;
use Konventix\Commerce\Queries\OrdersAwaitingSettlementQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Dashboard\AttentionItem;
use Konventix\Platform\Dashboard\AttentionProvider;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * "Payments pending" (step-5 §6, R71): per brand, orders still waiting for a
 * deferred payment (Vorkasse, Abendkasse) — for people who see orders. One
 * grouped query across the selected brands.
 */
final class PendingSettlementAttention implements AttentionProvider
{
    public function module(): string
    {
        return 'commerce';
    }

    public function query(): string
    {
        return OrdersAwaitingSettlementQuery::class;
    }

    public function items(Actor $actor, array $brandIds): array
    {
        $rows = app(ActionDispatcher::class)->as($actor)
            ->query(OrdersAwaitingSettlementQuery::class, $brandIds)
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
                key: "commerce.pending.{$brandId}",
                label: __('Payments pending: :brand', ['brand' => $names[$brandId] ?? $brandId]),
                count: (int) $row->orders,
                oldestAt: CarbonImmutable::parse((string) $row->oldest_at, 'UTC'),
                url: route('admin.orders.index', ['view' => 'awaiting-settlement', 'brand' => $brandId], absolute: false),
                severity: AttentionItem::SEVERITY_INFO,
            );
        }

        return $items;
    }
}
