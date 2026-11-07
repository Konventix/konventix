<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Concerns\FindsEventByApiKey;
use Konventix\Registration\Concerns\RequiresStringArgument;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\EventSummary;

/**
 * The event a token-API type create names (`POST …/events/{event}/registration-types`,
 * #738), behind the route's own capability `manage-registration-types` — not
 * `view-registrations`, so a token that may write the offer needs no second
 * grant to name the event. The console's create takes the event id from the
 * form and never checks it; here it comes from the path and `BrandScope`
 * keeps another brand's event out. Argument `[0]`: the event key.
 *
 * @implements Query<EventSummary>
 */
final class ApiManagedEventQuery implements Query
{
    use FindsEventByApiKey;
    use RequiresStringArgument;

    public static function capability(): BackedEnum
    {
        return Permission::ManageRegistrationTypes;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return $this->eventByKey($this->stringArgument($arguments[0] ?? null, 'the event key'));
    }
}
