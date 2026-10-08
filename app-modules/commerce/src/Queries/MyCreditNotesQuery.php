<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The credit notes issued against the payer's own orders (ADR-0048 point 2):
 * "my orders", the order page and the buyer's credit-note PDF.
 *
 * @implements Query<CreditNote>
 */
final class MyCreditNotesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return CreditNote::query()->whereIn('order_id', app(MyOrdersQuery::class)->for($actor)->select('id'));
    }
}
