<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\Registration;

/**
 * One event's registrations, for its figures (addendum §2.3 and §4): what
 * the event dashboard's stats endpoint and the console dashboard's tickets
 * card read, through `Stats\EventRegistrationStats`. Argument `[0]`: the
 * event ULID.
 *
 * Abandoned checkouts are left out (D-CHK-05): a cart that lapsed unpaid
 * is not a cancelled registration, so it must not inflate the "cancelled"
 * count.
 *
 * A person reads the registrations of the brands in their resolved console
 * scope; for an event of another brand, or no event at all, this Query
 * yields no registration rows, so the counts and "sold" figures that
 * `Stats\EventRegistrationStats` derives from it are zero and the endpoint
 * answers 200, as it always did. It narrows nothing else: the event's type
 * rows and quota capacities are read by `EventRegistrationStats` itself
 * (`withoutBrandScope()`, see its docblock). A system actor and an
 * unresolved scope read the event as given. Escapes `BrandScope`
 * (ADR-0029).
 *
 * @implements Query<Registration>
 */
final class EventRegistrationStatsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewRegistrations;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $eventId = $arguments[0] ?? '';
        $query = Registration::withoutBrandScope()->withoutAbandonedCheckout()
            ->where('registrations.event_id', is_string($eventId) ? $eventId : '');
        $scope = app(ConsoleScope::class);

        if ($actor->type === ActorType::System || ! $scope->isResolved()) {
            return $query;
        }

        return $query->whereIn('registrations.brand_id', $scope->brandIds());
    }
}
