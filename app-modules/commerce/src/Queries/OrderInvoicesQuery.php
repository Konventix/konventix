<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Invoice;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The invoices of the given brands, as the order list and the order page
 * show them (capability `ViewOrders`, what those pages gated on). The
 * invoice PDF is `InvoicesQuery` under `ViewInvoices`; keeping the two apart
 * means a role may see that an order has an invoice without being allowed to
 * download it. The controller narrows by `order_id`.
 *
 * Argument `[0]` is the list of brand ULIDs (the console passes
 * `ConsoleScope::brandIds()`): the list is the row authorization (ADR-0015
 * "Reads"), an empty list reads nothing. Escapes `BrandScope` because the
 * admin host resolves no brand (ADR-0029).
 *
 * @implements Query<Invoice>
 */
final class OrderInvoicesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewOrders;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return Invoice::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
