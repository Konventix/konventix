<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The payment reversals of the given brands (ADR-0057 point 8), for the
 * order list's open-reversals work list and the order page. Every row,
 * withdrawn disputes and the console's own refunds included; the controller
 * narrows to the open and final non-refund ones for the list.
 *
 * Argument `[0]` is the list of brand ULIDs (the console passes
 * `ConsoleScope::brandIds()`): the list is the row authorization (ADR-0015
 * "Reads"), an empty list reads nothing. Escapes `BrandScope` because the
 * admin host resolves no brand (ADR-0029).
 *
 * @implements Query<PaymentReversal>
 */
final class OrderReversalsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewOrders;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return PaymentReversal::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
