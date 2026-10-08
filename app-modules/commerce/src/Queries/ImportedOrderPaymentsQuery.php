<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Models\Payment;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;

/**
 * The payment attempts of the current brand, for the import API's order
 * listing; the controller narrows by the `order_id`s of the page it just read
 * through `ImportedOrdersQuery`. Same capability as that query (`ImportData`)
 * and the same brand scoping.
 *
 * @implements Query<Payment>
 */
final class ImportedOrderPaymentsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Payment::query();
    }
}
