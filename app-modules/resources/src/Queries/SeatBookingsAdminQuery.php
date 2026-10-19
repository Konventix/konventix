<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\ResourceBooking;

/**
 * The seat console's finder of one booking (addendum §2.3, §5 #4): the move
 * and release endpoints and the card's options find their booking here before
 * the write capability is checked. Argument `[0]`: the brand ULIDs to read,
 * narrowed to the resolved console scope. Escapes `BrandScope` (ADR-0029).
 *
 * @implements Query<ResourceBooking>
 */
final class SeatBookingsAdminQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewResources;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return ResourceBooking::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
