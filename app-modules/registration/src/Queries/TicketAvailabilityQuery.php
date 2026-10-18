<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Concerns\NarrowsToConsoleScope;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\Registration;

/**
 * The registrations behind the dashboard's "Tickets der nächsten
 * Veranstaltung" card (#514, step-2 addendum §4), for the brands in argument
 * `[0]` — never beyond the console scope, whatever a caller passes. The card
 * narrows the builder to one brand's next event and hands it to
 * `Stats\EventRegistrationStats`, the reader the event desk's stats card
 * uses, so both read "sold" and "capacity" the same way. Whoever may view
 * registrations may read how many tickets are sold.
 *
 * Escapes `BrandScope`: the admin host resolves no brand (ADR-0029).
 *
 * @implements Query<Registration>
 */
final class TicketAvailabilityQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewRegistrations;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return Registration::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, $brandIds));
    }
}
