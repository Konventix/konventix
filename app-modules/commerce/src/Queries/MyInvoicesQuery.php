<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Models\Invoice;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The invoices of the payer's own orders — "my orders", the order page and
 * the buyer's invoice PDF all read through here. Since the ADR-0015
 * conversion (spec §5.1) the PDF is payer-scoped like the credit-note
 * download beside it: a forwarded signed link answers 404 for anyone but the
 * payer; the signature stays as the second factor.
 *
 * @implements Query<Invoice>
 */
final class MyInvoicesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Invoice::query()->whereIn('order_id', app(MyOrdersQuery::class)->for($actor)->select('id'));
    }
}
