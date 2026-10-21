<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Konventix\Commerce\Enums\FulfillmentStatus;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Fulfillment\PickupCode;
use Konventix\Commerce\Models\Order;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Users\UserDirectory;

/**
 * The paid pickup orders a pickup point looks up (F5c, D-COM-22, D-COM-23):
 * orders with goods to collect (`pickup_at_event` and `pickup`) that are paid
 * and carry their pickup code — the rows `Fulfillment\PickupOrderViews` turns
 * into what the console of F5d and, later, the entrance app's
 * `PickupHandover::lookup()` read. Read under the same capability the
 * handover itself needs (`commerce.manage-products`, D-COM-31), so a person
 * who may hand goods over may find the order, and one who may not, may not.
 *
 * Arguments: `[0]` the list of brand ULIDs (`ConsoleScope::brandIds()` for the
 * console; a single brand for the contract) — the list is the row
 * authorization (ADR-0015 "Reads"), an empty list reads nothing, and a code of
 * another brand is simply not found; `[1]` an optional event ULID (a code of
 * another event is not found; null searches every event of the brands);
 * `[2]` an optional search term; `[3]` true to narrow to orders with a line
 * that is not handed over yet — a superset of the open ones, since a line a
 * refund credited back in full keeps its status (`PickupOrderData::$open` is
 * the exact answer).
 *
 * The term finds an order by its **pickup code**, typed in any case, with or
 * without the hyphen, as the QR payload, or just the first characters; by its
 * **order reference** (the last eight characters of the order id, what every
 * mail names); by the **ticket reference** of the ticket the order was bound
 * to at checkout (F5d: the last eight characters of the admission id, as the
 * ticket and the attendee list print them, `XXXX-XXXX`, typed with or without
 * the hyphen — at least four of them); or by the **buyer's name or e-mail**
 * (the billing party and the payer's account). Escapes `BrandScope` because
 * the admin host resolves no brand (ADR-0029). The server does the searching;
 * nothing is filtered on the client.
 *
 * @implements Query<Order>
 */
final class PickupOrdersQuery implements Query
{
    public function __construct(private readonly UserDirectory $users) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageProducts;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $eventId = isset($arguments[1]) && is_string($arguments[1]) && $arguments[1] !== '' ? $arguments[1] : null;
        $search = trim((string) ($arguments[2] ?? ''));
        $openOnly = (bool) ($arguments[3] ?? false);

        $orders = Order::withoutBrandScope()
            ->whereIn('orders.brand_id', $brandIds)
            ->whereIn('orders.fulfillment_type', [FulfillmentType::PickupAtEvent->value, FulfillmentType::Pickup->value])
            ->where('orders.status', OrderStatus::Paid->value)
            ->whereNotNull('orders.pickup_code');

        if ($eventId !== null) {
            $orders->where('orders.event_id', $eventId);
        }

        if ($openOnly) {
            $orders->whereExists(fn (QueryBuilder $lines): QueryBuilder => $lines
                ->selectRaw('1')
                ->from('order_lines')
                ->whereColumn('order_lines.order_id', 'orders.id')
                ->whereIn('order_lines.fulfillment_status', [FulfillmentStatus::Paid->value, FulfillmentStatus::Prepared->value]));
        }

        return $search === '' ? $orders : $this->matching($orders, $search, $brandIds);
    }

    /**
     * @param  Builder<Order>  $orders
     * @param  list<string>  $brandIds
     * @return Builder<Order>
     */
    private function matching(Builder $orders, string $search, array $brandIds): Builder
    {
        $contains = '%'.addcslashes($search, '\\%_').'%';
        $endsWith = '%'.addcslashes($search, '\\%_');
        $accountIds = array_column($this->users->search($search, $brandIds, 25), 'id');
        $code = PickupCode::normalise($search);
        $fragment = PickupCode::fragment($search);
        $codeLike = $fragment !== '' && preg_match('/^['.PickupCode::ALPHABET.']+$/', $fragment) === 1
            ? addcslashes($fragment, '\\%_').'%'
            : null;

        // The ticket reference is the tail of the admission id (Admission's
        // `TicketReference`); Commerce keeps the id on the order, not the
        // reference, so the tail is what is compared — typed with any dash or
        // space, like the code.
        $ticketLike = strlen($fragment) >= 4 && ctype_alnum($fragment) ? '%'.$fragment : null;

        return $orders->where(fn (Builder $match) => $match
            ->when($code !== null, fn (Builder $query) => $query->where('orders.pickup_code', $code))
            ->when($code === null && $codeLike !== null, fn (Builder $query) => $query->whereRaw("replace(orders.pickup_code, '-', '') like ?", [$codeLike]))
            ->when($ticketLike !== null, fn (Builder $query) => $query->orWhere('orders.admission_id', 'ilike', $ticketLike))
            ->orWhere('orders.id', 'ilike', $endsWith)
            ->orWhere('orders.billing_party->recipientName', 'ilike', $contains)
            ->orWhere('orders.billing_party->organizationName', 'ilike', $contains)
            ->orWhere('orders.billing_party->email', 'ilike', $contains)
            ->orWhereIn('orders.payer_user_id', $accountIds));
    }
}
