<?php

declare(strict_types=1);

namespace Konventix\Event\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The venues a token may manage, behind `event.manage-venues`: the slug
 * probe of the token API's create-or-update (`Api\VenueController`, addendum
 * §3.2). The request's brand scope is the row-level authorization, as for
 * `EventsQuery`: `ResolveApiBrand` fixes the brand.
 *
 * @implements Query<Venue>
 */
final class ManagedVenuesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageVenues;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Venue::query();
    }
}
