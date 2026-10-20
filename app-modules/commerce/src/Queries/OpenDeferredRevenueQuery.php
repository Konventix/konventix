<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Concerns\NarrowsToConsoleScope;

/**
 * The deferred money still open today for the given brands (argument 0):
 * pending payments on a deferred provider (ADR-0071) whose order is still
 * owed (`pending` or `payment_reversed`), narrowed to the console scope
 * (fail-closed) — the revenue card's "open" figure (step-5 §6, R71; #560).
 * Capability `commerce.view-invoices`, like `RevenueQuery`.
 *
 * @implements Query<Payment>
 */
final class OpenDeferredRevenueQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewInvoices;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $brandIds = $this->withinScope($actor, $brandIds);

        return Payment::withoutBrandScope()
            ->whereIn('payments.brand_id', $brandIds)
            ->where('payments.status', PaymentStatus::Pending)
            ->whereIn('payments.provider', SettlementAccount::DEFERRED_PROVIDERS)
            ->whereIn('payments.order_id', Order::withoutBrandScope()
                ->whereIn('brand_id', $brandIds)
                ->whereIn('status', [OrderStatus::Pending->value, OrderStatus::PaymentReversed->value])
                ->select('id'));
    }
}
