<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Users\UserDirectory;

/**
 * The orders the door cash desk (Kasse, #360) can take money for: one event's
 * orders (`orders.event_id`, #359) that hold a pending on-site payment, plus
 * the event's `payment_reversed` orders. Read under the booking capability,
 * the same one `BookPayment` carries, so the page and the write cannot
 * disagree (ADR-0018: separate from check-in).
 *
 * Arguments: `[0]` the list of brand ULIDs (`ConsoleScope::brandIds()`), `[1]`
 * the event ULID, `[2]` an optional search term. The search runs here, on
 * the server: buyer name or email (the billing party and the payer's account),
 * the order reference (the last eight characters of the order id) and the
 * registration short id (the last eight characters of a registration the
 * order settles). Orders settled outside this instance (#295) never list.
 *
 * @implements Query<Order>
 */
final class PosOrdersQuery implements Query
{
    public function __construct(private readonly UserDirectory $users) {}

    public static function capability(): BackedEnum
    {
        return Permission::BookPayment;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $eventId = (string) ($arguments[1] ?? '');
        $search = trim((string) ($arguments[2] ?? ''));

        $orders = app(OrdersQuery::class)->for($actor, $brandIds)
            ->where('orders.event_id', $eventId)
            ->whereNull('orders.legacy_source')
            ->whereIn('orders.status', [OrderStatus::Pending->value, OrderStatus::PaymentReversed->value])
            ->where(fn (Builder $open) => $open
                ->where('orders.status', OrderStatus::PaymentReversed->value)
                ->orWhereExists(fn (QueryBuilder $payments): QueryBuilder => $payments
                    ->selectRaw('1')
                    ->from('payments')
                    ->whereColumn('payments.order_id', 'orders.id')
                    ->where('payments.status', PaymentStatus::Pending->value)
                    ->where('payments.provider', SettlementAccount::PROVIDER_ON_SITE)));

        if ($search === '') {
            return $orders;
        }

        $contains = '%'.addcslashes($search, '\\%_').'%';
        $endsWith = '%'.addcslashes($search, '\\%_');
        $accountIds = array_column($this->users->search($search, $brandIds, 25), 'id');

        return $orders->where(fn (Builder $match) => $match
            ->where('orders.id', 'ilike', $endsWith)
            ->orWhereExists(fn (QueryBuilder $lines): QueryBuilder => $lines
                ->selectRaw('1')
                ->from('order_lines')
                ->whereColumn('order_lines.order_id', 'orders.id')
                ->where('order_lines.settles_kind', 'registration')
                ->where('order_lines.settles_ref', 'ilike', $endsWith))
            ->orWhere('orders.billing_party->recipientName', 'ilike', $contains)
            ->orWhere('orders.billing_party->organizationName', 'ilike', $contains)
            ->orWhere('orders.billing_party->email', 'ilike', $contains)
            ->orWhereIn('orders.payer_user_id', $accountIds));
    }
}
