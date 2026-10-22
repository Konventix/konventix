<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The goods lines of pickup orders the pickup point's console moves along
 * (F5d, D-COM-24): lines that carry a fulfillment status — never a deposit
 * line, never a registration line. The console finds the lines it hands to
 * `MarkLinePrepared` through this, under the capability the handover itself
 * needs (`commerce.manage-products`, D-COM-31).
 *
 * Argument `[0]` is the list of brand ULIDs (`ConsoleScope::brandIds()`): the
 * list is the row authorization (ADR-0015 "Reads"), an empty list reads
 * nothing; `[1]` is an optional order ULID to narrow to. Escapes `BrandScope`
 * because the admin host resolves no brand (ADR-0029).
 *
 * @implements Query<OrderLine>
 */
final class PickupLinesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageProducts;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $orderId = isset($arguments[1]) && is_string($arguments[1]) && $arguments[1] !== '' ? $arguments[1] : null;

        return OrderLine::withoutBrandScope()
            ->whereIn('order_lines.brand_id', $brandIds)
            ->where('order_lines.settles_kind', CartLineKind::Product->value)
            ->whereNotNull('order_lines.fulfillment_status')
            ->when($orderId !== null, fn (Builder $lines) => $lines->where('order_lines.order_id', $orderId));
    }
}
