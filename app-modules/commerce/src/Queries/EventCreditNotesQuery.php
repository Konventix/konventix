<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The credit notes against one event's orders (#92), the "refunded" figure of
 * the Event dashboard's money card. Read under `ViewOrders`, the card's own
 * capability: only the amounts are shown, never the documents (those stay
 * behind `ViewInvoices`).
 *
 * Arguments: `[0]` the list of brand ULIDs, `[1]` the event ULID.
 *
 * @implements Query<CreditNote>
 */
final class EventCreditNotesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewOrders;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $eventId = (string) ($arguments[1] ?? '');

        return CreditNote::withoutBrandScope()
            ->whereIn('credit_notes.brand_id', $brandIds)
            ->whereIn('credit_notes.order_id', app(OrdersQuery::class)
                ->for($actor, $brandIds)
                ->where('orders.event_id', $eventId)
                ->select('orders.id'));
    }
}
