<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Payment;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Concerns\NarrowsToConsoleScope;

/**
 * Succeeded payments of the given brands (argument 0), narrowed to the
 * console scope (fail-closed: a person whose scope is not resolved reads
 * nothing) — the revenue card's money in (step-5 §6, R71, §11.4:
 * `commerce.view-invoices`, the money figures' capability).
 *
 * @implements Query<Payment>
 */
final class RevenueQuery implements Query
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
            ->where('payments.status', PaymentStatus::Succeeded);
    }
}
