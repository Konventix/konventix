<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Order;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The orders a person may add a billing address to (and so issue the
 * invoice for): `OrdersQuery`'s rows under `IssueInvoices`, the capability
 * `addBillingAddress()` gated on.
 *
 * Argument `[0]` is the list of brand ULIDs (the console passes
 * `ConsoleScope::brandIds()`): the list is the row authorization (ADR-0015
 * "Reads"), an empty list reads nothing. Escapes `BrandScope` because the
 * admin host resolves no brand (ADR-0029).
 *
 * @implements Query<Order>
 */
final class OrdersToInvoiceQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::IssueInvoices;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(OrdersQuery::class)->for($actor, ...$arguments);
    }
}
