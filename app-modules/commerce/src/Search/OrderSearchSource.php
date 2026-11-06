<?php

declare(strict_types=1);

namespace Konventix\Commerce\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Queries\OrderInvoicesQuery;
use Konventix\Commerce\Queries\OrdersQuery;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Platform\Users\UserDirectory;

/**
 * Orders in the console search (#677, D-SRC-06): found by what the Orders page
 * searches (what the order settles, an invoice number, the billing party's
 * recipient, organization and e-mail, and the payer by name, username or
 * e-mail within the person's reach) through the page's own `OrdersQuery`
 * (`commerce.view-orders`), plus the order reference the page prints
 * (the last eight characters of the id) and a pasted order id, which the page
 * does not match but a reader copies from it. Abandoned checkouts stay out, as
 * on the page's default view (D-CHK-05). A hit shows the billing party's name
 * (else the reference), the reference and total, and the status. Orders of
 * erased accounts behave as on the page: the billing party the order carries
 * is what is shown (D-SRC-11). Every row names a billing party, so every row
 * is `personal` and a search that returns one is audited (D-SRC-07). With an
 * event picked only the orders Commerce linked to that event are found.
 *
 * The page's controller builds its search inline and leaves `%` and `_`
 * unescaped; that stays as it is (the list's behaviour is not this slice's to
 * change), and this source escapes with `LikeTerm`.
 */
final class OrderSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'commerce';
    }

    public function type(): string
    {
        return 'order';
    }

    public function query(): string
    {
        return OrdersQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $dispatcher = app(ActionDispatcher::class)->as($actor);
        $scope = app(ConsoleScope::class);
        $term = $request->term;
        $pattern = '%'.LikeTerm::escape($term).'%';

        // The payer by name, username or e-mail, within the reader's reach
        // only, as the page does (#486): one read, whatever the page size.
        $reachIsWhole = $scope->allBrandsAllowed() && array_diff($scope->brandIds(), $request->brandIds) === [];
        $personIds = array_column(app(UserDirectory::class)->search($term, $reachIsWhole ? null : $request->brandIds, 50), 'id');

        $invoices = $dispatcher->query(OrderInvoicesQuery::class, $request->brandIds)
            ->where('invoice_number', 'ilike', $pattern)
            ->select('order_id');

        // The billing fields of a `json` column: accent-insensitive, and the
        // two names (not the address) may match by similarity (LikeTerm).
        $billing = ['orders.billing_party->recipientName', 'orders.billing_party->organizationName', 'orders.billing_party->email'];

        $rows = LikeTerm::rank($dispatcher->query(OrdersQuery::class, $request->brandIds), $term, $billing)
            ->where('orders.status', '!=', OrderStatus::Abandoned)
            ->when($request->eventId !== null, fn (Builder $query) => $query->where('orders.event_id', $request->eventId))
            ->where(function (Builder $inner) use ($invoices, $pattern, $term, $personIds, $billing): void {
                $inner->orWhereIn('orders.id', $invoices);

                if (LikeTerm::couldBeKeyFragment($term)) {
                    $inner->orWhere('orders.settles_id', 'ilike', $pattern);
                }

                LikeTerm::addMatches($inner, $term, $billing);

                $inner
                    ->when($personIds !== [], fn (Builder $people) => $people->orWhereIn('orders.payer_user_id', $personIds))
                    // The printed reference is the tail of the id; a whole id
                    // is a ULID typed or pasted from a URL.
                    ->when(preg_match('/^[0-9a-hjkmnp-tv-z]{8}$/i', $term) === 1, fn (Builder $reference) => $reference->orWhere('orders.id', 'ilike', '%'.$term))
                    ->when(Str::isUlid($term), fn (Builder $key) => $key->orWhere('orders.id', Str::lower($term)));
            })
            ->orderByDesc('orders.created_at')
            ->limit($request->limit)
            ->get();

        $label = __('Orders');
        $results = [];

        /** @var Order $order */
        foreach ($rows as $order) {
            $reference = SettlementInstructions::orderReference($order);

            $results[] = new SearchResult(
                id: (string) $order->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $order->billing_party?->displayName() ?? $reference,
                url: route('admin.orders.show', $order->getKey(), absolute: false),
                subtitle: BrandLabel::subtitle([$reference, "{$order->total_gross} {$order->currency}"], (string) $order->brand_id),
                badge: $this->statusLabel($order->status),
                badgeState: match ($order->status) {
                    OrderStatus::Paid => SearchResult::STATE_OK,
                    OrderStatus::Pending, OrderStatus::PaymentReversed => SearchResult::STATE_WARNING,
                    OrderStatus::Cancelled, OrderStatus::Refunded, OrderStatus::Abandoned => SearchResult::STATE_DANGER,
                },
                personal: true,
                exact: $order->getKey() === Str::lower($term) || (strlen($term) === 8 && $reference === strtoupper($term)),
            );
        }

        return $results;
    }

    private function statusLabel(OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::Pending => __('Pending'),
            OrderStatus::Paid => __('Paid'),
            OrderStatus::Cancelled => __('Cancelled'),
            OrderStatus::Refunded => __('Refunded'),
            OrderStatus::PaymentReversed => __('Payment reversed'),
            OrderStatus::Abandoned => __('Abandoned'),
        };
    }
}
