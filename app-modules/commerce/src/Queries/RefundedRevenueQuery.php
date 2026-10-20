<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Actions\IssueCreditNote;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Concerns\NarrowsToConsoleScope;

/**
 * The refund credit notes of the given brands (argument 0), narrowed to the
 * console scope (fail-closed: a person whose scope is not resolved reads
 * nothing) — the revenue card's money back (step-5 §6, R71; #560). Only real
 * refunds: a cancellation credit note voids a never-paid Rechnung and a
 * transfer one re-bills, so no money went back. Capability
 * `commerce.view-invoices`, like `RevenueQuery`.
 *
 * @implements Query<CreditNote>
 */
final class RefundedRevenueQuery implements Query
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

        return CreditNote::withoutBrandScope()
            ->whereIn('credit_notes.brand_id', $brandIds)
            ->where('credit_notes.reason_code', IssueCreditNote::REASON_REFUND);
    }
}
