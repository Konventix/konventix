<?php

declare(strict_types=1);

namespace Konventix\Commerce\Search;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Queries\OrderInvoicesQuery;
use Konventix\Commerce\Queries\OrdersQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * An invoice number typed in full, as one exact-hit row that opens its order
 * (#677). A part of a number finds the order through `OrderSearchSource`, as
 * the Orders page does; this row exists so that a whole number jumps straight
 * to the right order and ranks first. It reads `OrderInvoicesQuery` under the
 * page's own capability (`commerce.view-orders`): the invoice PDF stays behind
 * `view-invoices` and is not offered here. The number matches whole and
 * ignoring case, with `%` and `_` literal. A hit shows the number, the billing
 * party it addresses and whether it is paid; it is `personal` (D-SRC-07). With
 * an event picked, only invoices of orders linked to that event are found.
 */
final class InvoiceSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'commerce';
    }

    public function type(): string
    {
        return 'invoice';
    }

    public function query(): string
    {
        return OrderInvoicesQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $dispatcher = app(ActionDispatcher::class)->as($actor);

        $rows = $dispatcher->query(OrderInvoicesQuery::class, $request->brandIds)
            ->where('invoice_number', 'ilike', LikeTerm::escape($request->term))
            ->when($request->eventId !== null, fn (Builder $query) => $query->whereIn(
                'order_id',
                $dispatcher->query(OrdersQuery::class, $request->brandIds)->where('orders.event_id', $request->eventId)->select('orders.id'),
            ))
            ->orderBy('invoice_number')
            ->limit($request->limit)
            ->get();

        $label = __('Invoices');
        $results = [];

        /** @var Invoice $invoice */
        foreach ($rows as $invoice) {
            $paid = $invoice->paid_at !== null;

            $results[] = new SearchResult(
                id: (string) $invoice->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $invoice->invoice_number,
                url: route('admin.orders.show', $invoice->order_id, absolute: false),
                subtitle: BrandLabel::subtitle([$invoice->billing_party->displayName()], (string) $invoice->brand_id),
                badge: $paid ? __('Paid') : __('Pending'),
                badgeState: $paid ? SearchResult::STATE_OK : SearchResult::STATE_WARNING,
                personal: true,
                exact: true,
            );
        }

        return $results;
    }
}
