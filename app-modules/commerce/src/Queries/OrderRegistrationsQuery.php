<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The registration lines of one order (#360), which the POS page's poll turns
 * into "has a ticket been issued for each of them". Read under the booking
 * capability: a cash-desk account need not hold `ViewOrders`. Argument `[0]`
 * is the list of brand ULIDs, `[1]` the order ULID.
 *
 * @implements Query<OrderLine>
 */
final class OrderRegistrationsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::BookPayment;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return OrderLine::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->where('order_id', (string) ($arguments[1] ?? ''))
            ->where('settles_kind', 'registration')
            ->whereNotNull('settles_ref')
            ->orderBy('position');
    }
}
