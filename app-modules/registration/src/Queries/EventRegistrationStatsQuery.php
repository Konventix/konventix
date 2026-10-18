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
 * A person reads the rows of the brands in their resolved console scope; an
 * event of another brand, or no event at all, is simply empty — the stats
 * endpoint answers 200 with zeros for it, as it always did. A system actor
 * and an unresolved scope read the event as given. Escapes `BrandScope`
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
        $query = Registration::withoutBrandScope()->where('registrations.event_id', is_string($eventId) ? $eventId : '');
        $scope = app(ConsoleScope::class);

        if ($actor->type === ActorType::System || ! $scope->isResolved()) {
            return $query;
        }

        return $query->whereIn('registrations.brand_id', $scope->brandIds());
    }
}
